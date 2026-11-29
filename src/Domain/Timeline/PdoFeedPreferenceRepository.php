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

use function array_is_list;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function trim;

use const JSON_THROW_ON_ERROR;

final class PdoFeedPreferenceRepository implements FeedPreferenceRepository
{
	public function __construct(private readonly Connection $db)
	{
	}

	public function preference(string $userId): ?FeedPreference
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT user_id, hide_replies, hide_boosts, thread_sort, reply_mode, sources, languages, updated_at FROM '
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
			sources: self::decodeList($row['sources'] ?? null, FeedPreference::SOURCES),
			languages: self::decodeList($row['languages'] ?? null, []),
		);
	}

	/**
	 * A stored JSON list, leniently: a hand-edited or pre-upgrade value falls
	 * back to the default instead of making every read fail. The constructor
	 * still validates the entries, so a corrupt row fails loudly rather than
	 * silently changing what the reader sees.
	 *
	 * @param list<string> $fallback
	 *
	 * @return list<string>
	 */
	private static function decodeList(mixed $value, array $fallback): array
	{
		if (!is_string($value) || trim($value) === '') {
			return $fallback;
		}

		try {
			$decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return $fallback;
		}

		if (!is_array($decoded) || !array_is_list($decoded)) {
			return $fallback;
		}

		$strings = [];
		foreach ($decoded as $item) {
			if (is_string($item)) {
				$strings[] = $item;
			}
		}

		// An empty list can never be a stored source selection, and for
		// languages it reads the same as the fallback anyway.
		return $strings === [] ? $fallback : $strings;
	}

	public function savePreference(FeedPreference $preference): void
	{
		$parameters = [
			'user_id' => $preference->userId,
			'hide_replies' => $preference->hideReplies ? 1 : 0,
			'hide_boosts' => $preference->hideBoosts ? 1 : 0,
			'thread_sort' => $preference->threadSort,
			'reply_mode' => $preference->replyMode,
			'sources' => json_encode($preference->sources, JSON_THROW_ON_ERROR),
			'languages' => json_encode($preference->languages, JSON_THROW_ON_ERROR),
			'updated_at' => Time::format($preference->updatedAt),
		];

		if ($this->preference($preference->userId) !== null) {
			try {
				$this->db->execute(
					'UPDATE ' . FeedPreferenceSchema::TABLE . ' SET'
					. ' hide_replies = :hide_replies, hide_boosts = :hide_boosts,'
					. ' thread_sort = :thread_sort, reply_mode = :reply_mode,'
					. ' sources = :sources, languages = :languages,'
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
				. ' (user_id, hide_replies, hide_boosts, thread_sort, reply_mode, sources, languages, updated_at)'
				. ' VALUES (:user_id, :hide_replies, :hide_boosts, :thread_sort, :reply_mode,'
				. ' :sources, :languages, :updated_at)',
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
