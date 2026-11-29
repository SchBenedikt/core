<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PDOException;
use Throwable;

use function in_array;
use function is_string;

final class PdoFeedPreferenceRepository implements FeedPreferenceRepository
{
	public function __construct(private readonly Connection $db)
	{
	}

	public function preference(string $userId): ?FeedPreference
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT user_id, hide_replies, hide_boosts, thread_sort, reply_mode, updated_at FROM '
				. FeedPreferenceSchema::TABLE . ' WHERE user_id = :user',
				['user' => $userId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed preference could not be read.', 0, $exception);
		}

		if ($row === null) {
			return null;
		}

		$replyMode = is_string($row['reply_mode'] ?? null)
			&& in_array($row['reply_mode'], FeedPreference::REPLY_MODES, true)
			? $row['reply_mode']
			: null;

		return new FeedPreference(
			userId: (string) $row['user_id'],
			hideReplies: (int) $row['hide_replies'] === 1,
			hideBoosts: (int) $row['hide_boosts'] === 1,
			updatedAt: Time::parse((string) $row['updated_at']),
			threadSort: is_string($row['thread_sort']) ? $row['thread_sort'] : FeedPreference::DEFAULT_THREAD_SORT,
			replyMode: $replyMode,
		);
	}

	public function savePreference(FeedPreference $preference): void
	{
		$parameters = [
			'user_id' => $preference->userId,
			'hide_replies' => $preference->hideReplies ? 1 : 0,
			'hide_boosts' => $preference->hideBoosts ? 1 : 0,
			'thread_sort' => $preference->threadSort,
			'reply_mode' => $preference->replyMode,
			'updated_at' => Time::format($preference->updatedAt),
		];

		if ($this->preference($preference->userId) !== null) {
			try {
				$this->db->execute(
					'UPDATE ' . FeedPreferenceSchema::TABLE . ' SET'
					. ' hide_replies = :hide_replies, hide_boosts = :hide_boosts,'
					. ' thread_sort = :thread_sort, reply_mode = :reply_mode,'
					. ' updated_at = :updated_at WHERE user_id = :user_id',
					$parameters,
				);
			} catch (PDOException $exception) {
				throw new DatabaseException('Feed preference could not be saved.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . FeedPreferenceSchema::TABLE
				. ' (user_id, hide_replies, hide_boosts, thread_sort, reply_mode, updated_at)'
				. ' VALUES (:user_id, :hide_replies, :hide_boosts, :thread_sort, :reply_mode, :updated_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('Feed preference could not be stored.', 0, $exception);
		}
	}

	public function deletePreference(string $userId): void
	{
		try {
			$this->db->execute(
				'DELETE FROM ' . FeedPreferenceSchema::TABLE . ' WHERE user_id = :user_id',
				['user_id' => $userId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed preference could not be deleted.', 0, $exception);
		}
	}
}
