<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain\Atproto;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsEvent;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsFirehose;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PdsFirehoseTest extends TestCase
{
	public function testAfterReturnsEventsStrictlyPastTheCursorInOrder(): void
	{
		$firehose = $this->firehoseWithEvents(3);

		self::assertSame([2, 3], array_map(static fn (PdsEvent $event): int => $event->seq, $firehose->after(1)));
		self::assertSame([], $firehose->after(3));
		self::assertSame([1], array_map(static fn (PdsEvent $event): int => $event->seq, $firehose->after(0, 1)));
	}

	public function testStartingCursorDefaultsToTheHeadAndAcceptsTheHead(): void
	{
		$firehose = $this->firehoseWithEvents(3);

		self::assertSame(3, $firehose->startingCursor(null));
		self::assertSame(3, $firehose->startingCursor(''));
		self::assertSame(3, $firehose->startingCursor('3'));
		self::assertSame(1, $firehose->startingCursor('1'));
	}

	public function testAStandardCursorAheadOfTheLogIsRefused(): void
	{
		$firehose = $this->firehoseWithEvents(3);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('ahead of the event log');
		$firehose->startingCursor('99');
	}

	public function testAMalformedCursorIsRefused(): void
	{
		$firehose = $this->firehoseWithEvents(1);

		$this->expectException(InvalidArgumentException::class);
		$firehose->startingCursor('-1');
	}

	private function firehoseWithEvents(int $count): PdsFirehose
	{
		$repository = new InMemoryPdsRepository();
		for ($i = 1; $i <= $count; $i++) {
			$repository->appendEvent(new PdsEvent(
				seq: 0,
				did: 'did:plc:alice',
				commitCid: 'bafycommit' . $i,
				rev: 'rev' . $i,
				sinceRev: '',
				ops: [['action' => 'create', 'path' => 'app.bsky.feed.post/3k' . $i, 'cid' => 'bafy' . $i]],
				blocks: '',
				blobs: [],
				createdAt: '2026-11-11T10:00:00Z',
			));
		}

		return new PdsFirehose($repository);
	}
}
