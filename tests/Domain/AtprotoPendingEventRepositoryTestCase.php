<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEvent;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingKind;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both pending-hint queues must satisfy: rows are keyed by
 * `(source, kind, subject)`, a repeated hint refreshes the claim but keeps
 * the attempt history, and `pending` returns the oldest claims first.
 */
abstract class AtprotoPendingEventRepositoryTestCase extends TestCase
{
	abstract protected function repository(): AtprotoPendingEventRepository;

	public function testEnqueueDeduplicatesAndRefreshesTheClaim(): void
	{
		$repository = $this->repository();
		$first = AtprotoPendingEvent::forRecord(
			'relay',
			'did:plc:alice',
			'app.bsky.feed.post',
			'abc',
			'cid-1',
			Time::parse('2026-11-11T10:00:00Z'),
		);
		$repository->enqueue($first);

		$repository->recordAttempt('relay', AtprotoPendingKind::RecordDelete, $first->subject(), Time::parse('2026-11-11T10:05:00Z'));

		// A repeated hint keeps the attempt history and fills a missing cid.
		$again = AtprotoPendingEvent::forRecord(
			'relay',
			'did:plc:alice',
			'app.bsky.feed.post',
			'abc',
			null,
			Time::parse('2026-11-11T10:10:00Z'),
		);
		$repository->enqueue($again);

		$pending = $repository->pending(10);
		self::assertCount(1, $pending);
		self::assertSame(1, $pending[0]->attempts);
		self::assertSame('cid-1', $pending[0]->cid);
		self::assertSame('2026-11-11T10:10:00Z', Time::format($pending[0]->receivedAt));
		self::assertSame('2026-11-11T10:05:00Z', Time::format($pending[0]->lastAttemptAt));
	}

	public function testPendingIsOldestFirstAndBounded(): void
	{
		$repository = $this->repository();
		$repository->enqueue(AtprotoPendingEvent::forAccount('relay', 'did:plc:c', Time::parse('2026-11-11T10:02:00Z')));
		$repository->enqueue(AtprotoPendingEvent::forAccount('relay', 'did:plc:a', Time::parse('2026-11-11T10:00:00Z')));
		$repository->enqueue(AtprotoPendingEvent::forAccount('relay', 'did:plc:b', Time::parse('2026-11-11T10:01:00Z')));
		// A different kind on the same DID is a separate claim.
		$repository->enqueue(AtprotoPendingEvent::forRecord(
			'relay',
			'did:plc:a',
			'app.bsky.feed.post',
			'x',
			'cid-x',
			Time::parse('2026-11-11T10:03:00Z'),
		));

		$pending = $repository->pending(10);
		self::assertSame(
			['did:plc:a', 'did:plc:b', 'did:plc:c', 'at://did:plc:a/app.bsky.feed.post/x'],
			array_map(static fn (AtprotoPendingEvent $e): string => $e->subject(), $pending),
		);

		self::assertCount(2, $repository->pending(2));
	}

	public function testRemoveAndAttemptOnMissingRowsAreSafe(): void
	{
		$repository = $this->repository();
		$event = AtprotoPendingEvent::forAccount('relay', 'did:plc:a', Time::parse('2026-11-11T10:00:00Z'));

		$repository->remove('relay', AtprotoPendingKind::AccountUnavailable, $event->subject());
		$repository->recordAttempt('relay', AtprotoPendingKind::AccountUnavailable, $event->subject(), Time::parse('2026-11-11T10:01:00Z'));

		self::assertSame([], $repository->pending(10));

		$repository->enqueue($event);
		$repository->remove('relay', AtprotoPendingKind::AccountUnavailable, $event->subject());
		self::assertSame([], $repository->pending(10));
	}
}
