<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPost;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ScheduledPostService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FixedInboxResolver;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A schedule write and its publish-job enqueue must commit or roll back
 * together: a queue failure after the row committed left a scheduled post
 * that silently never published, with no marker to retry from.
 */
final class ScheduledPostTransactionTest extends TestCase
{
	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoScheduledPostRepository $scheduled;

	private PdoJobQueue $queue;

	private ArrayConfig $config;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		PostSchema::create($this->connection);
		PollSchema::create($this->connection);
		ScheduledPostSchema::create($this->connection);
		JobSchema::create($this->connection);
		$this->scheduled = new PdoScheduledPostRepository($this->connection);
		$this->queue = new PdoJobQueue($this->connection, $this->clock, new RandomIdGenerator());
		$this->config = new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]);
	}

	public function testARescheduleCommitsItsRowAndPublishJobTogether(): void
	{
		$this->seedScheduled();

		$this->service($this->queue)->reschedule(
			'alice',
			'sp-1',
			Time::parse('2026-11-12T10:00:00Z'),
		);

		$scheduled = $this->scheduled->find('sp-1');
		self::assertNotNull($scheduled);
		self::assertSame('2026-11-12T10:00:00Z', Time::format($scheduled->scheduledAt));
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	public function testAFailingEnqueueKeepsTheOldSchedule(): void
	{
		$this->seedScheduled();

		try {
			$this->service(new RejectingJobQueue())->reschedule(
				'alice',
				'sp-1',
				Time::parse('2026-11-12T10:00:00Z'),
			);
			self::fail('Expected the publish enqueue to fail.');
		} catch (RuntimeException) {
			// The reschedule and its publish job share one transaction.
		}

		$scheduled = $this->scheduled->find('sp-1');
		self::assertNotNull($scheduled);
		self::assertSame('2026-11-13T10:00:00Z', Time::format($scheduled->scheduledAt));
		self::assertSame(0, $this->countRows(JobSchema::TABLE));
	}

	public function testARescheduleCanBeRetriedAfterAFailedEnqueue(): void
	{
		$this->seedScheduled();

		try {
			$this->service(new RejectingJobQueue())->reschedule(
				'alice',
				'sp-1',
				Time::parse('2026-11-12T10:00:00Z'),
			);
			self::fail('Expected the publish enqueue to fail.');
		} catch (RuntimeException) {
		}

		$this->service($this->queue)->reschedule(
			'alice',
			'sp-1',
			Time::parse('2026-11-12T10:00:00Z'),
		);

		$scheduled = $this->scheduled->find('sp-1');
		self::assertNotNull($scheduled);
		self::assertSame('2026-11-12T10:00:00Z', Time::format($scheduled->scheduledAt));
		self::assertSame(1, $this->countRows(JobSchema::TABLE));
	}

	private function service(JobQueue $queue): ScheduledPostService
	{
		$posts = new PdoPostRepository($this->connection);
		$postService = new PostService(
			posts: $posts,
			attachments: new InMemoryAttachmentRepository(),
			queue: new InMemoryJobQueue($this->clock, new RandomIdGenerator()),
			inboxes: new FixedInboxResolver(['https://remote.example/inbox']),
			activities: new ActivityFactory($this->config),
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			transactions: $this->connection,
		);

		return new ScheduledPostService(
			scheduled: $this->scheduled,
			posts: $postService,
			postReads: $posts,
			attachments: new InMemoryAttachmentRepository(),
			queue: $queue,
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			config: $this->config,
			transactions: $this->connection,
		);
	}

	private function seedScheduled(): void
	{
		$this->scheduled->insert(new ScheduledPost(
			id: 'sp-1',
			authorId: 'alice',
			postId: 'post-1',
			content: 'later',
			visibility: Visibility::Public,
			scheduledAt: Time::parse('2026-11-13T10:00:00Z'),
			createdAt: Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
