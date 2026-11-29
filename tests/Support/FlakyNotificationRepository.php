<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationRecordStatus;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use DateTimeImmutable;

/**
 * Fails the first few inserts, then delegates to the real store.
 *
 * Recovery tests need a notification write that loses once and succeeds on
 * the retry — a permanently broken table cannot show convergence.
 */
final class FlakyNotificationRepository implements NotificationRepository
{
	private int $failuresLeft;

	public function __construct(
		private readonly NotificationRepository $inner,
		int $failures = 1,
	) {
		$this->failuresLeft = $failures;
	}

	public function insert(Notification $notification): void
	{
		if ($this->failuresLeft > 0) {
			$this->failuresLeft--;
			throw new DatabaseException('The notification write failed once.');
		}

		$this->inner->insert($notification);
	}

	public function find(string $id): ?Notification
	{
		return $this->inner->find($id);
	}

	public function listFor(
		string $recipientId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
		array $types = [],
		array $excludeTypes = [],
		bool $includeRead = false,
		array $excludeActorIds = [],
		?string $accountId = null,
	): array {
		return $this->inner->listFor(
			$recipientId,
			$limit,
			$before,
			$beforeId,
			$after,
			$afterId,
			$types,
			$excludeTypes,
			$includeRead,
			$excludeActorIds,
			$accountId,
		);
	}

	public function countReadBefore(DateTimeImmutable $before): int
	{
		return $this->inner->countReadBefore($before);
	}

	public function deleteReadBefore(DateTimeImmutable $before, int $limit = 500): int
	{
		return $this->inner->deleteReadBefore($before, $limit);
	}

	public function markRead(string $id, string $recipientId, DateTimeImmutable $readAt): bool
	{
		return $this->inner->markRead($id, $recipientId, $readAt);
	}

	public function markAllRead(string $recipientId, DateTimeImmutable $readAt): int
	{
		return $this->inner->markAllRead($recipientId, $readAt);
	}

	public function countUnread(
		string $recipientId,
		?string $accountId = null,
		array $types = [],
		array $excludeTypes = [],
		array $excludeActorIds = [],
	): int {
		return $this->inner->countUnread($recipientId, $accountId, $types, $excludeTypes, $excludeActorIds);
	}

	public function markStatusForActor(
		string $recipientId,
		string $actorId,
		NotificationRecordStatus $from,
		NotificationRecordStatus $to,
	): int {
		return $this->inner->markStatusForActor($recipientId, $actorId, $from, $to);
	}
}
