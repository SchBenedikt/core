<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Interaction\PdoReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionSchema;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * An outbound reaction and its federation delivery must commit or roll back
 * together: a queue write that fails after the reaction row commits would
 * strand the interaction, because the idempotent retry sees the stored row
 * and never enqueues the delivery again.
 */
final class ReactionTransactionTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private const OBJECT = 'https://remote.example/notes/9';

	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoReactionRepository $reactions;

	private PdoJobQueue $queue;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		ReactionSchema::create($this->connection);
		RemotePostSchema::create($this->connection);
		FollowingSchema::create($this->connection);
		JobSchema::create($this->connection);
		$this->reactions = new PdoReactionRepository($this->connection);
		$this->queue = new PdoJobQueue($this->connection, $this->clock, new RandomIdGenerator());
	}

	public function testALikeCommitsItsRowAndDeliveryJobTogether(): void
	{
		$this->seedFollowAndRemotePost();

		$this->service($this->queue)->likeRemote('alice', self::OBJECT);

		self::assertNotNull($this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		));
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
		$job = $this->connection->fetchOne('SELECT type FROM ' . JobSchema::TABLE);
		self::assertSame(JobType::FEDERATION_DELIVER, $job['type']);
	}

	public function testAFailingDeliveryRollsBackTheReactionRow(): void
	{
		$this->seedFollowAndRemotePost();

		try {
			$this->service(new RejectingJobQueue())->likeRemote('alice', self::OBJECT);
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
			// The reaction insert and the job share one transaction.
		}

		self::assertSame(0, $this->countRows(ReactionSchema::TABLE));
		self::assertSame(0, $this->countRows(JobSchema::TABLE));
	}

	public function testARetryAfterAFailedDeliveryEnqueuesAgain(): void
	{
		$this->seedFollowAndRemotePost();

		try {
			$this->service(new RejectingJobQueue())->likeRemote('alice', self::OBJECT);
			self::fail('Expected the delivery enqueue to fail.');
		} catch (RuntimeException) {
		}

		$this->service($this->queue)->likeRemote('alice', self::OBJECT);

		self::assertNotNull($this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		));
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	public function testAnUndoKeepsItsRowWhenTheDeliveryFails(): void
	{
		$this->seedFollowAndRemotePost();
		$this->service($this->queue)->likeRemote('alice', self::OBJECT);
		self::assertSame(1, $this->countRows(JobSchema::TABLE));

		try {
			$this->service(new RejectingJobQueue())->unlikeRemote('alice', self::OBJECT);
			self::fail('Expected the undo delivery to fail.');
		} catch (RuntimeException) {
			// The delete and its Undo job share one transaction.
		}

		self::assertNotNull($this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		));

		$this->service($this->queue)->unlikeRemote('alice', self::OBJECT);

		self::assertNull($this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		));
		self::assertSame(2, $this->countRows(JobSchema::TABLE));
	}

	private function service(JobQueue $queue): ReactionService
	{
		$remoteActors = new class implements RemoteActorFetcher {
			public function fetch(string $actorId): \AlohaSocial\Core\Domain\Federation\RemoteActor
			{
				return new \AlohaSocial\Core\Domain\Federation\RemoteActor(
					actorId: $actorId,
					keyId: $actorId . '#main-key',
					inboxUrl: 'https://remote.example/users/bob/inbox',
					publicKeyPem: 'test-public-key',
				);
			}
		};

		return new ReactionService(
			posts: new InMemoryPostRepository(),
			favourites: new InMemoryFavouriteRepository(),
			reactions: $this->reactions,
			followers: new \AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository(),
			following: new PdoFollowingRepository($this->connection),
			blocks: new InMemoryBlockRepository(),
			activities: new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			])),
			queue: $queue,
			clock: $this->clock,
			mutes: new InMemoryMuteRepository(),
			remotePosts: new PdoRemotePostRepository($this->connection),
			inboundBlocks: new InMemoryInboundBlockRepository(),
			remoteActors: $remoteActors,
			transactions: $this->connection,
		);
	}

	private function seedFollowAndRemotePost(): void
	{
		(new PdoFollowingRepository($this->connection))->insert(new FollowedActor(
			id: 'follow-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));

		(new PdoRemotePostRepository($this->connection))->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'A remote post',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: Visibility::Public,
		));
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
