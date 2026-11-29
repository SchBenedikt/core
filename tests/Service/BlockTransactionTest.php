<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\BlockSchema;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\BlockActor;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A block and its signed Block/Undo(Block) delivery must commit or roll
 * back together: the old best-effort enqueue swallowed queue failures
 * after the row committed, permanently losing the federation signal with
 * no retry marker.
 */
final class BlockTransactionTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoBlockRepository $blocks;

	private PdoJobQueue $queue;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		BlockSchema::create($this->connection);
		JobSchema::create($this->connection);
		$this->blocks = new PdoBlockRepository($this->connection);
		$this->queue = new PdoJobQueue($this->connection, $this->clock, new RandomIdGenerator());
	}

	public function testABlockCommitsItsRowAndDeliveryJobTogether(): void
	{
		$this->service($this->queue)->block(new BlockActor('alice', self::ACTOR));

		self::assertNotNull($this->blocks->findByActor('alice', self::ACTOR));
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	public function testAFailingDeliveryRollsBackTheBlock(): void
	{
		try {
			$this->service(new RejectingJobQueue())->block(new BlockActor('alice', self::ACTOR));
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
			// The block row and its Block job share one transaction.
		}

		self::assertNull($this->blocks->findByActor('alice', self::ACTOR));
		self::assertSame(0, $this->countRows(JobSchema::TABLE));
	}

	public function testAnUnblockKeepsItsRowWhenTheUndoDeliveryFails(): void
	{
		$this->service($this->queue)->block(new BlockActor('alice', self::ACTOR));
		$block = $this->blocks->findByActor('alice', self::ACTOR);
		self::assertNotNull($block);

		try {
			$this->service(new RejectingJobQueue())->unblock('alice', $block->id);
			self::fail('Expected the undo delivery to fail.');
		} catch (RuntimeException) {
			// The delete and its Undo(Block) job share one transaction.
		}

		self::assertNotNull($this->blocks->findByActor('alice', self::ACTOR));

		$this->service($this->queue)->unblock('alice', $block->id);

		self::assertNull($this->blocks->findByActor('alice', self::ACTOR));
		self::assertSame(2, $this->countRows(JobSchema::TABLE));
	}

	private function service(JobQueue $queue): BlockService
	{
		return new BlockService(
			blocks: $this->blocks,
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			queue: $queue,
			activities: new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			])),
			inboxes: new class implements ActorInboxResolver {
				public function inboxFor(string $actorId): ?string
				{
					return 'https://remote.example/users/bob/inbox';
				}
			},
			transactions: $this->connection,
		);
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
