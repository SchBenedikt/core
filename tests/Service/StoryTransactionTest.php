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
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Domain\Story\StorySchema;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\Story\StoryAccess;
use AlohaSocial\Core\Service\Story\StoryService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A story write and its federation fan-out must commit or roll back
 * together: a queue failure mid-fan-out must not leave a story row some
 * followers never heard about, nor a soft-delete the peers still show.
 */
final class StoryTransactionTest extends TestCase
{
	private const INBOX = 'https://remote.example/users/carol/inbox';

	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoStoryRepository $stories;

	private PdoJobQueue $queue;

	private ArrayConfig $config;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		StorySchema::create($this->connection);
		FollowerSchema::create($this->connection);
		JobSchema::create($this->connection);
		$this->stories = new PdoStoryRepository($this->connection);
		$this->queue = new PdoJobQueue($this->connection, $this->clock, new RandomIdGenerator());
		$this->config = new ArrayConfig(['social' => [
			'instance.url' => 'https://social.example',
			'stories.enabled' => 'true',
			'stories.ttl_hours' => '24',
		]]);
	}

	public function testADeleteCommitsItsSoftDeleteAndDeliveryTogether(): void
	{
		$this->seedStoryAndFollower();

		$this->service($this->queue)->delete('alice', 'story-1');

		$story = $this->stories->find('story-1');
		self::assertNotNull($story);
		self::assertTrue($story->isDeleted());
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	public function testAFailingFanOutKeepsTheStoryAlive(): void
	{
		$this->seedStoryAndFollower();

		try {
			$this->service(new RejectingJobQueue())->delete('alice', 'story-1');
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
			// The soft delete and its Delete deliveries share one transaction.
		}

		$story = $this->stories->find('story-1');
		self::assertNotNull($story);
		self::assertFalse($story->isDeleted());
		self::assertSame(0, $this->countRows(JobSchema::TABLE));
	}

	public function testADeleteCanBeRetriedAfterAFailedFanOut(): void
	{
		$this->seedStoryAndFollower();

		try {
			$this->service(new RejectingJobQueue())->delete('alice', 'story-1');
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
		}

		$this->service($this->queue)->delete('alice', 'story-1');

		$story = $this->stories->find('story-1');
		self::assertNotNull($story);
		self::assertTrue($story->isDeleted());
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	private function service(JobQueue $queue): StoryService
	{
		$followers = new PdoFollowerRepository($this->connection);
		$activities = new ActivityFactory($this->config);

		return new StoryService(
			config: $this->config,
			stories: $this->stories,
			access: new StoryAccess(
				$followers,
				new InMemoryFollowingRepository(),
				$activities,
				$this->clock,
			),
			media: null,
			followers: $followers,
			following: new InMemoryFollowingRepository(),
			queue: $queue,
			activities: $activities,
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			transactions: $this->connection,
		);
	}

	private function seedStoryAndFollower(): void
	{
		$now = Time::parse('2026-11-11T10:00:00Z');
		$this->stories->insert(new Story(
			'story-1',
			'alice',
			true,
			'https://social.example/stories/story-1',
			'',
			$now,
			$now->modify('+24 hours'),
			'a1',
		));

		(new PdoFollowerRepository($this->connection))->insert(new Follower(
			id: 'follower-1',
			localUserId: 'alice',
			actorId: 'https://remote.example/users/carol',
			inboxUrl: self::INBOX,
			followedAt: $now,
			state: FollowState::Accepted,
		));
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
