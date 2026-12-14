<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Api\NotificationFilter;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Filter\InMemoryFilterRuleRepository;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Notification\PdoNotificationRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\LocalAccountService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

use function sprintf;
use function str_contains;

/**
 * The filtered unread count walks every unread page, so it must load each
 * page's posts in one bounded read instead of one `find()` per row. Against
 * PDO that was O(unread) queries on every badge poll.
 */
final class NotificationFilterBatchTest extends TestCase
{
	public function testTheUnreadWalkLoadsPostsInBoundedBatches(): void
	{
		$clock = new FrozenClock(Time::parse('2026-11-11T12:00:00Z'));
		$db = new CountingConnection(TestDatabase::create());
		$posts = new PdoPostRepository($db);
		$notifications = new PdoNotificationRepository($db);

		$posts->insert(new Post(
			id: 'post-visible',
			authorId: 'bob',
			content: 'an ordinary mention',
			visibility: Visibility::Public,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		$posts->insert(new Post(
			id: 'post-hidden',
			authorId: 'bob',
			content: 'a spoiler mention',
			visibility: Visibility::Public,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		$notifications->insert(new Notification(
			id: 'notification-visible',
			recipientId: 'alice',
			actorId: 'bob',
			type: NotificationType::Mention,
			postId: 'post-visible',
			createdAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		for ($index = 44; $index >= 0; --$index) {
			$notifications->insert(new Notification(
				id: sprintf('notification-hidden-%02d', $index),
				recipientId: 'alice',
				actorId: 'bob',
				type: NotificationType::Mention,
				postId: 'post-hidden',
				createdAt: Time::parse('2026-11-11T09:30:00Z')->modify(sprintf('+%d seconds', $index)),
			));
		}

		$filters = new FilterService(
			new InMemoryFilterRuleRepository(),
			$clock,
			new SequenceIdGenerator('filter-'),
		);
		$filters->create(
			'alice',
			'Spoilers',
			FilterAction::Hide,
			[FilterContext::Notifications],
			[new FilterKeyword('spoiler')],
		);

		$accounts = new LocalAccountService(
			null,
			new NotificationService($notifications, $clock),
			new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://localhost:8080'],
			])),
			$clock,
		);
		$filter = new NotificationFilter($accounts, $filters, $posts);

		$db->postQueries = 0;
		self::assertSame(1, $filter->unreadCount('alice'));
		// 46 unread rows walk in pages of 40. Each page loads its posts with
		// one findMany (post row plus its attachment/hashtag batches, about
		// three statements), so the walk stays in single figures; the
		// per-row find() it replaced needed roughly three per notification.
		self::assertLessThanOrEqual(10, $db->postQueries);
	}
}

/**
 * Counts every statement that touches the post table.
 */
final class CountingConnection implements Connection
{
	public int $postQueries = 0;

	public function __construct(
		private readonly Connection $inner,
	) {
	}

	public function execute(string $sql, array $parameters = []): int
	{
		$this->count($sql);

		return $this->inner->execute($sql, $parameters);
	}

	public function fetchAll(string $sql, array $parameters = []): array
	{
		$this->count($sql);

		return $this->inner->fetchAll($sql, $parameters);
	}

	public function fetchOne(string $sql, array $parameters = []): ?array
	{
		$this->count($sql);

		return $this->inner->fetchOne($sql, $parameters);
	}

	public function fetchValue(string $sql, array $parameters = []): mixed
	{
		$this->count($sql);

		return $this->inner->fetchValue($sql, $parameters);
	}

	public function transaction(callable $work): mixed
	{
		return $this->inner->transaction(fn (): mixed => $work($this));
	}

	public function driver(): string
	{
		return $this->inner->driver();
	}

	private function count(string $sql): void
	{
		if (str_contains($sql, 'social_post')) {
			$this->postQueries++;
		}
	}
}
