<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowerSchema;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowRequestService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A follow-request answer and its signed Accept/Reject delivery must commit
 * or roll back together: a queue failure after the state claim committed
 * would mark the request answered while the peer never received a response,
 * and the conditional update would refuse every later retry.
 */
final class FollowRequestTransactionTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoFollowerRepository $followers;

	private PdoJobQueue $queue;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		FollowerSchema::create($this->connection);
		JobSchema::create($this->connection);
		$this->followers = new PdoFollowerRepository($this->connection);
		$this->queue = new PdoJobQueue($this->connection, $this->clock, new RandomIdGenerator());
	}

	public function testAnAcceptCommitsItsStateAndDeliveryJobTogether(): void
	{
		$this->seedPendingRequest();

		$this->service($this->queue)->accept('alice', 'req-1');

		$follower = $this->followers->find('req-1');
		self::assertNotNull($follower);
		self::assertSame(FollowState::Accepted, $follower->state);
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
		$job = $this->connection->fetchOne('SELECT type FROM ' . JobSchema::TABLE);
		self::assertSame(JobType::FEDERATION_DELIVER, $job['type']);
	}

	public function testAFailingDeliveryKeepsTheRequestPending(): void
	{
		$this->seedPendingRequest();

		try {
			$this->service(new RejectingJobQueue())->accept('alice', 'req-1');
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
			// The state claim and the job share one transaction.
		}

		$follower = $this->followers->find('req-1');
		self::assertNotNull($follower);
		self::assertSame(FollowState::Pending, $follower->state);
		self::assertSame(0, $this->countRows(JobSchema::TABLE));
	}

	public function testAnAnswerCanBeRetriedAfterAFailedDelivery(): void
	{
		$this->seedPendingRequest();

		try {
			$this->service(new RejectingJobQueue())->reject('alice', 'req-1');
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
		}

		$this->service($this->queue)->accept('alice', 'req-1');

		$follower = $this->followers->find('req-1');
		self::assertNotNull($follower);
		self::assertSame(FollowState::Accepted, $follower->state);
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	private function service(JobQueue $queue): FollowRequestService
	{
		return new FollowRequestService(
			followers: $this->followers,
			followerService: new FollowerService($this->followers, $this->clock, new RandomIdGenerator()),
			activities: new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			])),
			queue: $queue,
			transactions: $this->connection,
		);
	}

	private function seedPendingRequest(): void
	{
		$this->followers->insert(new Follower(
			id: 'req-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
			state: FollowState::Pending,
			followActivity: [
				'@context' => 'https://www.w3.org/ns/activitystreams',
				'id' => 'https://remote.example/follows/1',
				'type' => 'Follow',
				'actor' => self::ACTOR,
				'object' => 'https://social.example/@alice',
			],
		));
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
