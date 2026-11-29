<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationPolicyAction;
use AlohaSocial\Core\Domain\Notification\NotificationRecordStatus;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSenderCategory;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both notification repositories must satisfy.
 */
abstract class NotificationRepositoryTestCase extends TestCase
{
	abstract protected function repository(): NotificationRepository;

	public function testInsertFindAndProject(): void
	{
		$repository = $this->repository();
		$notification = $this->notification('n1', 'alice', 'bob', NotificationType::Favourite, 'p1');

		$repository->insert($notification);

		$stored = $repository->find('n1');
		self::assertSame('alice', $stored?->recipientId);
		self::assertSame('bob', $stored?->actorId);
		self::assertSame(NotificationType::Favourite, $stored?->type);
		self::assertSame('p1', $stored?->postId);
		self::assertSame('2026-11-11T10:00:00Z', $stored?->toArray()['created_at']);
		self::assertNull($repository->find('unknown'));
	}

	public function testARepeatedIdIsRefused(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('n1', 'alice', 'bob', NotificationType::Follow, null));

		$this->expectException(DatabaseException::class);

		$repository->insert($this->notification('n1', 'alice', 'bob', NotificationType::Follow, null));
	}

	public function testListIsScopedNewestFirstWithIdTieBreak(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('aaa', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('cccc', 'alice', 'carol', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));
		$repository->insert($this->notification('bbb', 'alice', 'dave', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));
		$repository->insert($this->notification('other', 'carol', 'bob', NotificationType::Follow, null, '2026-11-11T10:03:00Z'));

		self::assertSame(
			['cccc', 'bbb', 'aaa'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor('alice', 10)),
		);
		self::assertSame([], $repository->listFor('nobody', 10));
	}

	public function testBeforeAndAfterAreExclusiveAndKeepSameSecondIds(): void
	{
		$repository = $this->repository();
		$time = Time::parse('2026-11-11T10:02:00Z');
		$repository->insert($this->notification('aaa', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));
		$repository->insert($this->notification('bbb', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));
		$repository->insert($this->notification('ccc', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));

		self::assertSame(
			['aaa', 'ccc'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				10,
				$time,
				'bbb',
			)),
		);
		self::assertSame(
			['ccc'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				10,
				$time,
			)),
		);
		self::assertSame(
			['bbb'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				10,
				null,
				null,
				$time,
				'aaa',
			)),
		);
	}

	public function testTypeFiltersAreAppliedBeforeTheLimit(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('f1', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('v1', 'alice', 'carol', NotificationType::Favourite, 'p1', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('f2', 'alice', 'dave', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));

		self::assertSame(
			['f2', 'f1'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				10,
				null,
				null,
				null,
				null,
				[NotificationType::Follow],
			)),
		);
		self::assertSame(
			['f2', 'f1'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				10,
				null,
				null,
				null,
				null,
				[],
				[NotificationType::Favourite],
			)),
		);
		self::assertSame(
			['f2'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				1,
				null,
				null,
				null,
				null,
				[NotificationType::Follow],
			)),
		);
	}

	public function testExcludedActorsAreFilteredFromListsAndUnreadCounts(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('b1', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('b2', 'alice', 'bob', NotificationType::Favourite, 'p1', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('c1', 'alice', 'carol', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));

		self::assertSame(
			['c1'],
			array_map(
				static fn (Notification $notification): string => $notification->id,
				$repository->listFor(
					'alice',
					10,
					excludeActorIds: ['bob'],
				),
			),
		);
		self::assertSame(
			['c1'],
			array_map(
				static fn (Notification $notification): string => $notification->id,
				$repository->listFor(
					'alice',
					1,
					excludeActorIds: ['bob'],
				),
			),
		);
		self::assertSame(1, $repository->countUnread('alice', excludeActorIds: ['bob']));
		self::assertSame(0, $repository->countUnread('alice', excludeActorIds: ['bob', 'carol']));
	}

	public function testAccountIdNarrowsTheListToOneActor(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('b1', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('c1', 'alice', 'carol', NotificationType::Favourite, 'p1', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('b2', 'alice', 'bob', NotificationType::Favourite, 'p2', '2026-11-11T10:02:00Z'));
		$repository->insert($this->notification('other', 'carol', 'bob', NotificationType::Follow, null, '2026-11-11T10:03:00Z'));

		self::assertSame(
			['b2', 'b1'],
			array_map(
				static fn (Notification $notification): string => $notification->id,
				$repository->listFor('alice', 10, accountId: 'bob'),
			),
		);
		self::assertSame(
			['c1'],
			array_map(
				static fn (Notification $notification): string => $notification->id,
				$repository->listFor('alice', 10, accountId: 'carol'),
			),
		);
		self::assertSame([], $repository->listFor('alice', 10, accountId: 'nobody'));
	}

	public function testReadMarkerIsScopedIdempotentAndHidesByDefault(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('n1', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('n2', 'alice', 'carol', NotificationType::Favourite, 'p1', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('n3', 'bob', 'bob', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));

		$readAt = Time::parse('2026-11-11T10:03:00Z');
		self::assertTrue($repository->markRead('n1', 'alice', $readAt));
		self::assertTrue($repository->find('n1')?->isRead());
		self::assertSame('2026-11-11T10:03:00Z', $repository->find('n1')?->toArray()['read_at']);

		// A repeat keeps the first marker and still reports success.
		self::assertTrue($repository->markRead('n1', 'alice', Time::parse('2026-11-11T10:04:00Z')));
		self::assertSame('2026-11-11T10:03:00Z', $repository->find('n1')?->toArray()['read_at']);

		self::assertFalse($repository->markRead('n2', 'bob', $readAt));
		self::assertFalse($repository->markRead('missing', 'alice', $readAt));
		self::assertFalse($repository->find('n2')?->isRead());

		self::assertSame(
			['n2'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor('alice', 10)),
		);
		self::assertSame(
			['n2', 'n1'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor(
				'alice',
				10,
				null,
				null,
				null,
				null,
				[],
				[],
				true,
			)),
		);
		self::assertSame(
			['n3'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor('bob', 10)),
		);
	}

	public function testMarkAllReadIsScopedAndNewRowsStayUnread(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('n1', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('n2', 'alice', 'carol', NotificationType::Favourite, 'p1', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('n3', 'bob', 'bob', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));

		self::assertSame(2, $repository->countUnread('alice'));
		self::assertSame(1, $repository->countUnread('bob'));
		self::assertSame(2, $repository->markAllRead('alice', Time::parse('2026-11-11T10:03:00Z')));
		self::assertSame(0, $repository->markAllRead('alice', Time::parse('2026-11-11T10:04:00Z')));
		self::assertSame(0, $repository->countUnread('alice'));
		self::assertSame(1, $repository->countUnread('bob'));
		self::assertSame([], $repository->listFor('alice', 10));

		$repository->insert($this->notification('n4', 'alice', 'dave', NotificationType::Follow, null, '2026-11-11T10:05:00Z'));

		self::assertSame(1, $repository->countUnread('alice'));
		self::assertSame(
			['n4'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor('alice', 10)),
		);
		self::assertCount(3, $repository->listFor(
			'alice',
			10,
			null,
			null,
			null,
			null,
			[],
			[],
			true,
		));
	}

	public function testUnreadCountSupportsActorTypeAndExcludeFilters(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('f1', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('v1', 'alice', 'bob', NotificationType::Favourite, 'p1', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('f2', 'alice', 'carol', NotificationType::Follow, null, '2026-11-11T10:02:00Z'));

		self::assertSame(3, $repository->countUnread('alice'));
		self::assertSame(2, $repository->countUnread('alice', 'bob'));
		self::assertSame(1, $repository->countUnread('alice', 'carol'));
		self::assertSame(2, $repository->countUnread('alice', null, [NotificationType::Follow]));
		self::assertSame(1, $repository->countUnread('alice', null, [], [NotificationType::Follow]));
		self::assertSame(1, $repository->countUnread('alice', 'carol', [NotificationType::Follow]));

		self::assertTrue($repository->markRead('v1', 'alice', Time::parse('2026-11-11T10:03:00Z')));

		self::assertSame(2, $repository->countUnread('alice'));
		self::assertSame(1, $repository->countUnread('alice', 'bob'));
		self::assertSame(0, $repository->countUnread('alice', null, [NotificationType::Favourite]));
	}

	public function testReadCleanupIsBoundedAndNeverRemovesUnreadRows(): void
	{
		$repository = $this->repository();
		$repository->insert($this->notification('old-a', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:00:00Z', '2026-11-11T10:01:00Z'));
		$repository->insert($this->notification('old-b', 'alice', 'carol', NotificationType::Follow, null, '2026-11-11T10:00:00Z', '2026-11-11T10:02:00Z'));
		$repository->insert($this->notification('unread', 'alice', 'dave', NotificationType::Follow, null, '2026-11-11T10:00:00Z'));
		$repository->insert($this->notification('fresh', 'alice', 'bob', NotificationType::Follow, null, '2026-11-11T10:10:00Z', '2026-11-11T10:11:00Z'));

		self::assertSame(2, $repository->countReadBefore(Time::parse('2026-11-11T10:05:00Z')));
		self::assertSame(1, $repository->deleteReadBefore(Time::parse('2026-11-11T10:05:00Z'), 1));
		self::assertNull($repository->find('old-a'));
		self::assertNotNull($repository->find('old-b'));
		self::assertNotNull($repository->find('unread'));
		self::assertNotNull($repository->find('fresh'));

		self::assertSame(1, $repository->deleteReadBefore(Time::parse('2026-11-11T10:05:00Z'), 10));
		self::assertSame(0, $repository->countReadBefore(Time::parse('2026-11-11T10:05:00Z')));
		self::assertSame(0, $repository->deleteReadBefore(Time::parse('2026-11-11T10:05:00Z'), 10));
	}

	public function testHeldAndDroppedRowsStayStoredButOutOfListsAndCounts(): void
	{
		$repository = $this->repository();
		$repository->insert(new Notification(
			'visible',
			'alice',
			'bob',
			NotificationType::Follow,
			null,
			Time::parse('2026-11-11T10:00:00Z'),
			status: NotificationRecordStatus::Visible,
			policyCategory: NotificationSenderCategory::Follower,
			policyAction: NotificationPolicyAction::Allow,
		));
		$repository->insert(new Notification(
			'held',
			'alice',
			'carol',
			NotificationType::Follow,
			null,
			Time::parse('2026-11-11T10:01:00Z'),
			status: NotificationRecordStatus::Held,
			conversationId: 'thread-1',
			policyCategory: NotificationSenderCategory::Stranger,
			policyAction: NotificationPolicyAction::Hold,
		));
		$repository->insert(new Notification(
			'dropped',
			'alice',
			'dave',
			NotificationType::Follow,
			null,
			Time::parse('2026-11-11T10:02:00Z'),
			status: NotificationRecordStatus::Dropped,
			policyCategory: NotificationSenderCategory::Stranger,
			policyAction: NotificationPolicyAction::Drop,
		));

		self::assertSame(1, $repository->countUnread('alice'));
		self::assertSame(
			['visible'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor('alice', 10)),
		);
		self::assertSame(NotificationRecordStatus::Held, $repository->find('held')?->effectiveStatus());
		self::assertSame('thread-1', $repository->find('held')?->conversationId);

		self::assertSame(1, $repository->markStatusForActor(
			'alice',
			'carol',
			NotificationRecordStatus::Held,
			NotificationRecordStatus::Visible,
		));
		self::assertSame(2, $repository->countUnread('alice'));
		self::assertSame(
			['held', 'visible'],
			array_map(static fn (Notification $notification): string => $notification->id, $repository->listFor('alice', 10)),
		);

		// A row written before the policy existed has no status and stays visible.
		$repository->insert($this->notification('legacy', 'alice', 'erin', NotificationType::Follow, null, '2026-11-11T09:00:00Z'));
		self::assertSame(3, $repository->countUnread('alice'));
	}

	private function notification(
		string $id,
		string $recipientId,
		string $actorId,
		NotificationType $type,
		?string $postId,
		string $createdAt = '2026-11-11T10:00:00Z',
		?string $readAt = null,
	): Notification {
		return new Notification(
			$id,
			$recipientId,
			$actorId,
			$type,
			$postId,
			Time::parse($createdAt),
			$readAt === null ? null : Time::parse($readAt),
		);
	}
}
