<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\Federation\FederationDeliveryHandler;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A follow edge and its delivery job share one transaction: a queue that
 * refuses the push must not leave a pending follow nobody will ever
 * deliver, and a refused Undo must not lose the edge it was meant to
 * preserve. Part of #205.
 */
final class FollowingTransactionTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoFollowingRepository $following;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		FollowingSchema::create($this->connection);
		$this->following = new PdoFollowingRepository($this->connection);
	}

	public function testAFollowCommitsItsRowAndDeliveryJobTogether(): void
	{
		$service = $this->service(new InMemoryJobQueue($this->clock, new RandomIdGenerator()));

		$result = $service->follow('alice', self::ACTOR, self::INBOX);

		self::assertTrue($result->created);
		self::assertNotNull($this->following->find('alice', self::ACTOR));
	}

	public function testARejectedQueueLeavesNoFollowRow(): void
	{
		$service = $this->service(new RejectingJobQueue());

		try {
			$service->follow('alice', self::ACTOR, self::INBOX);
			self::fail('Expected the delivery queue to fail.');
		} catch (RuntimeException) {
			// The follow insert and the queue push share one transaction.
		}

		self::assertNull($this->following->find('alice', self::ACTOR));
		self::assertSame(0, $this->countRows(FollowingSchema::TABLE));
	}

	public function testARejectedUndoKeepsTheFollowEdge(): void
	{
		$this->service(new InMemoryJobQueue($this->clock, new RandomIdGenerator()))
			->follow('alice', self::ACTOR, self::INBOX);
		$followed = $this->following->find('alice', self::ACTOR);
		self::assertNotNull($followed);

		$service = $this->service(new RejectingJobQueue());

		try {
			$service->unfollowById('alice', $followed->id);
			self::fail('Expected the delivery queue to fail.');
		} catch (RuntimeException) {
			// The Undo push and the row removal share one transaction.
		}

		self::assertNotNull($this->following->find('alice', self::ACTOR));
	}

	private function service(JobQueue $queue): FollowingService
	{
		return new FollowingService(
			following: $this->following,
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			activities: new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			])),
			// follow() requires a delivery path even though the queue above
			// handles every push in these tests; it is never invoked.
			delivery: new FederationDeliveryHandler(
				new FakeHttpClient(),
				RsaKeyPair::generate(),
				$this->clock,
				new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			),
			queue: $queue,
			transactions: $this->connection,
		);
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
