<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use DateTimeImmutable;

use function count;
use function strcmp;

/** In-memory feed read anchors for tests and the demo assembly. */
final class InMemoryFeedMarkerRepository implements FeedMarkerRepository
{
	/** @var array<string, FeedMarker> */
	private array $markers = [];

	public function find(string $userId, string $feed): ?FeedMarker
	{
		return $this->markers[FeedMarker::idFor($userId, $feed)] ?? null;
	}

	public function countForUser(string $userId): int
	{
		$feeds = [];
		foreach ($this->markers as $marker) {
			if ($marker->userId === $userId) {
				$feeds[$marker->feed] = true;
			}
		}

		return count($feeds);
	}

	public function save(FeedMarker $marker): void
	{
		$existing = $this->markers[$marker->id] ?? null;
		if ($existing === null) {
			$this->markers[$marker->id] = $marker;
			return;
		}

		$newer = $marker->anchorAt > $existing->anchorAt
			|| ($marker->anchorAt == $existing->anchorAt
				&& strcmp($marker->anchorPostId, $existing->anchorPostId) > 0);
		if ($newer) {
			$this->markers[$marker->id] = $marker;
		}
	}

	public function clear(string $userId, string $feed): void
	{
		unset($this->markers[FeedMarker::idFor($userId, $feed)]);
	}
}
