<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;

use function array_slice;
use function array_values;
use function max;
use function strcmp;
use function usort;

/**
 * In-memory pending-hint queue, mirroring the SQL primary key.
 */
final class InMemoryAtprotoPendingEventRepository implements AtprotoPendingEventRepository
{
	/** @var array<string, AtprotoPendingEvent> keyed by source, kind and subject */
	private array $events = [];

	public function enqueue(AtprotoPendingEvent $event): void
	{
		$key = $this->key($event->source, $event->kind, $event->subject());
		$existing = $this->events[$key] ?? null;

		// A repeated hint refreshes the claim but keeps the attempt history.
		$this->events[$key] = $existing === null
			? $event
			: new AtprotoPendingEvent(
				source: $event->source,
				kind: $event->kind,
				did: $event->did,
				receivedAt: $event->receivedAt,
				collection: $event->collection,
				rkey: $event->rkey,
				uri: $event->uri,
				cid: $event->cid ?? $existing->cid,
				attempts: $existing->attempts,
				lastAttemptAt: $existing->lastAttemptAt,
			);
	}

	public function pending(int $limit): array
	{
		$events = array_values($this->events);
		usort($events, static function (AtprotoPendingEvent $a, AtprotoPendingEvent $b): int {
			$byTime = $a->receivedAt <=> $b->receivedAt;

			return $byTime !== 0 ? $byTime : strcmp($a->subject(), $b->subject());
		});

		return array_slice($events, 0, max(1, $limit));
	}

	public function remove(string $source, AtprotoPendingKind $kind, string $subject): void
	{
		unset($this->events[$this->key($source, $kind, $subject)]);
	}

	public function recordAttempt(string $source, AtprotoPendingKind $kind, string $subject, DateTimeImmutable $at): void
	{
		$key = $this->key($source, $kind, $subject);
		$existing = $this->events[$key] ?? null;
		if ($existing === null) {
			return;
		}

		$this->events[$key] = new AtprotoPendingEvent(
			source: $existing->source,
			kind: $existing->kind,
			did: $existing->did,
			receivedAt: $existing->receivedAt,
			collection: $existing->collection,
			rkey: $existing->rkey,
			uri: $existing->uri,
			cid: $existing->cid,
			attempts: $existing->attempts + 1,
			lastAttemptAt: $at,
		);
	}

	private function key(string $source, AtprotoPendingKind $kind, string $subject): string
	{
		return $source . '|' . $kind->value . '|' . $subject;
	}
}
