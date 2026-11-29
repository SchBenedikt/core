<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\BoostService;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FixedInboxResolver;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A boost and its timeline event must commit or roll back together: a
 * stream write that fails inside the transaction cannot leave a boost row
 * whose lifecycle event was never recorded.
 */
final class BoostTransactionTest extends TestCase
{
	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoPostRepository $posts;

	private PdoBoostRepository $boosts;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		PostSchema::create($this->connection);
		PollSchema::create($this->connection);
		BoostSchema::create($this->connection);
		$this->posts = new PdoPostRepository($this->connection);
		$this->boosts = new PdoBoostRepository($this->connection);
	}

	public function testABoostCommitsItsRowAndStreamEventTogether(): void
	{
		$post = $this->postService()->create(new CreatePost(
			authorId: 'alice',
			content: 'boost me',
			postId: 'tx-boost-target',
		));

		$events = $this->createMock(EventBroker::class);
		$events->expects(self::once())->method('publish');

		$result = $this->boostService($events)->boost('bob', $post->id);

		self::assertTrue($result->created);
		self::assertNotNull($this->boosts->findByUserAndPost('bob', $post->id));
	}

	public function testAFailingStreamEventRollsBackTheBoostRow(): void
	{
		$post = $this->postService()->create(new CreatePost(
			authorId: 'alice',
			content: 'boost me',
			postId: 'tx-boost-target',
		));

		$events = $this->createMock(EventBroker::class);
		$events->method('publish')->willThrowException(new RuntimeException('broker down'));

		try {
			$this->boostService($events)->boost('bob', $post->id);
			self::fail('Expected the stream event write to fail.');
		} catch (RuntimeException) {
			// The boost insert and the event share one transaction.
		}

		self::assertNull($this->boosts->findByUserAndPost('bob', $post->id));
		self::assertSame(0, $this->countRows(BoostSchema::TABLE));
	}

	public function testAFailingStreamEventKeepsAnExistingBoostOnUnboost(): void
	{
		$post = $this->postService()->create(new CreatePost(
			authorId: 'alice',
			content: 'boost me',
			postId: 'tx-boost-target',
		));

		$this->boostService(null)->boost('bob', $post->id);
		self::assertNotNull($this->boosts->findByUserAndPost('bob', $post->id));

		$events = $this->createMock(EventBroker::class);
		$events->method('publish')->willThrowException(new RuntimeException('broker down'));

		try {
			$this->boostService($events)->unboost('bob', $post->id);
			self::fail('Expected the stream event write to fail.');
		} catch (RuntimeException) {
			// The delete and its event share one transaction.
		}

		self::assertNotNull($this->boosts->findByUserAndPost('bob', $post->id));
	}

	private function postService(): PostService
	{
		return new PostService(
			posts: $this->posts,
			attachments: new InMemoryAttachmentRepository(),
			queue: new InMemoryJobQueue($this->clock, new RandomIdGenerator()),
			inboxes: new FixedInboxResolver(['https://remote.example/inbox']),
			activities: new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			])),
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			transactions: $this->connection,
		);
	}

	private function boostService(?EventBroker $events): BoostService
	{
		return new BoostService(
			posts: $this->postService(),
			boosts: $this->boosts,
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			events: $events,
			transactions: $this->connection,
		);
	}

	private function countRows(string $table): int
	{
		return (int) $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $table);
	}
}
