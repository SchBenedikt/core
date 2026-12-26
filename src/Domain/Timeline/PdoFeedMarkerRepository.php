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

/** SQL persistence for per-account feed read anchors. */
final class PdoFeedMarkerRepository implements FeedMarkerRepository
{
	public function __construct(private readonly Connection $db)
	{
	}

	public function find(string $userId, string $feed): ?FeedMarker
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT id, user_id, feed, anchor_post_id, anchor_at, updated_at FROM '
				. FeedMarkerSchema::TABLE . ' WHERE id = :id',
				['id' => FeedMarker::idFor($userId, $feed)],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed marker could not be read.', 0, $exception);
		}

		return $row === null ? null : new FeedMarker(
			id: (string) $row['id'],
			userId: (string) $row['user_id'],
			feed: (string) $row['feed'],
			anchorPostId: (string) $row['anchor_post_id'],
			anchorAt: Time::parse((string) $row['anchor_at']),
			updatedAt: Time::parse((string) $row['updated_at']),
		);
	}

	public function countForUser(string $userId): int
	{
		try {
			$value = $this->db->fetchValue(
				'SELECT COUNT(DISTINCT feed) FROM ' . FeedMarkerSchema::TABLE . ' WHERE user_id = :user',
				['user' => $userId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed markers could not be counted.', 0, $exception);
		}

		return (int) $value;
	}

	public function save(FeedMarker $marker): void
	{
		// Insert-or-ignore first. The atomic upsert removes the read-then-insert
		// race between two first writers for one feed: a plain INSERT would hit
		// the unique index and, inside a PostgreSQL transaction, abort it.
		try {
			$this->db->execute(
				'INSERT INTO ' . FeedMarkerSchema::TABLE
				. ' (id, user_id, feed, anchor_post_id, anchor_at, updated_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?)'
				. ' ON CONFLICT (id) DO NOTHING',
				[
					$marker->id,
					$marker->userId,
					$marker->feed,
					$marker->anchorPostId,
					Time::format($marker->anchorAt),
					Time::format($marker->updatedAt),
				],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed marker could not be saved.', 0, $exception);
		}

		// The anchor is monotonic: only a strictly newer position (or the same
		// second with a later id, matching timeline tie-break order) replaces
		// the stored one, so a stale client cannot rewind the read position.
		$timestamp = Time::format($marker->anchorAt);
		try {
			$this->db->execute(
				'UPDATE ' . FeedMarkerSchema::TABLE
				. ' SET anchor_post_id = ?, anchor_at = ?, updated_at = ?'
				. ' WHERE id = ? AND (anchor_at < ?'
				. ' OR (anchor_at = ? AND anchor_post_id < ?))',
				[
					$marker->anchorPostId,
					$timestamp,
					Time::format($marker->updatedAt),
					$marker->id,
					$timestamp,
					$timestamp,
					$marker->anchorPostId,
				],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed marker could not be advanced.', 0, $exception);
		}
	}

	public function clear(string $userId, string $feed): void
	{
		try {
			$this->db->execute(
				'DELETE FROM ' . FeedMarkerSchema::TABLE . ' WHERE id = ?',
				[FeedMarker::idFor($userId, $feed)],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed marker could not be cleared.', 0, $exception);
		}
	}
}
