<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\PdoRemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpoint;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpointSchema;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCursor;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillState;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The checkpoint row is the resume point of a queued backfill, so the SQL
 * adapter must round-trip the cursor, the counters and the state exactly.
 */
final class RemoteBackfillCheckpointStoreTest extends TestCase
{
	private Connection $database;

	private FrozenClock $clock;

	private PdoRemoteBackfillCheckpointStore $store;

	protected function setUp(): void
	{
		$this->database = new PdoConnection(new PDO('sqlite::memory:'));
		$this->clock = new FrozenClock(Time::parse('2026-11-11T12:00:00Z'));
		$this->store = new PdoRemoteBackfillCheckpointStore($this->database);
	}

	public function testTheSchemaUpgradeIsIdempotent(): void
	{
		RemoteBackfillCheckpointSchema::upgrade($this->database);
		RemoteBackfillCheckpointSchema::upgrade($this->database);

		self::assertSame(
			1,
			(int) $this->database->fetchValue(
				"SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . RemoteBackfillCheckpointSchema::TABLE . "'",
			),
		);
	}

	public function testACheckpointRoundTripsThroughSql(): void
	{
		RemoteBackfillCheckpointSchema::create($this->database);

		$begin = RemoteBackfillCheckpoint::begin(
			'https://remote.example/users/bob',
			'https://remote.example/users/bob/outbox',
			50,
			5,
			$this->clock->now(),
		);
		$this->store->save($begin);

		$advanced = $begin->progress(
			new RemoteBackfillCursor('https://remote.example/users/bob/outbox?page=2', false, 7),
			3,
			40,
			12,
			25,
			3,
			RemoteBackfillState::Running,
			$this->clock->now(),
		);
		$this->store->save($advanced);

		$stored = $this->store->find('https://remote.example/users/bob');
		self::assertNotNull($stored);
		self::assertSame('https://remote.example/users/bob/outbox', $stored->outboxUrl);
		self::assertSame(RemoteBackfillState::Running, $stored->state);
		self::assertSame('https://remote.example/users/bob/outbox?page=2', $stored->cursor?->pageUrl);
		self::assertFalse($stored->cursor?->embedded);
		self::assertSame(7, $stored->cursor?->itemOffset);
		self::assertSame(50, $stored->maxItems);
		self::assertSame(5, $stored->maxPages);
		self::assertSame(3, $stored->pages);
		self::assertSame(40, $stored->items);
		self::assertSame(12, $stored->stored);
		self::assertSame(25, $stored->duplicates);
		self::assertSame(3, $stored->skipped);
		self::assertNull($stored->lastError);
		self::assertEquals($begin->createdAt, $stored->createdAt);

		$failed = $stored->fail('pagination_scope', $this->clock->now());
		$this->store->save($failed);

		$stored = $this->store->find('https://remote.example/users/bob');
		self::assertSame(RemoteBackfillState::Failed, $stored?->state);
		self::assertSame('pagination_scope', $stored?->lastError);
		// The cursor survives a failure so a later decision can resume.
		self::assertSame(7, $stored?->cursor?->itemOffset);
	}

	public function testAnEmbeddedCursorAndEmptyRunRoundTrip(): void
	{
		RemoteBackfillCheckpointSchema::create($this->database);

		$begin = RemoteBackfillCheckpoint::begin('actor', 'https://remote.example/outbox', 10, 2, $this->clock->now());
		$this->store->save($begin);

		$stored = $this->store->find('actor');
		self::assertNull($stored?->cursor);
		self::assertSame(0, $stored?->pages);

		$embedded = $begin->progress(
			new RemoteBackfillCursor('https://remote.example/outbox', true, 0),
			1,
			0,
			0,
			0,
			0,
			RemoteBackfillState::Running,
			$this->clock->now(),
		);
		$this->store->save($embedded);

		$stored = $this->store->find('actor');
		self::assertTrue($stored?->cursor?->embedded);
	}
}
