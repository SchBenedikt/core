<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use Throwable;

use function array_map;
use function array_values;
use function implode;

/**
 * Per-reader dismissed suggestions in SQL.
 *
 * The composite key is the upsert boundary, so dismissing twice updates one
 * row. The candidate intersection is one indexed query per suggestions
 * read, bounded by the candidate page the service fetched.
 */
final class PdoDismissedSuggestionRepository implements DismissedSuggestionRepository
{
	private const COLUMNS = 'user_id, target_id, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function save(DismissedSuggestion $dismissal): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . DismissedSuggestionSchema::TABLE
				. ' (user_id, target_id, created_at) VALUES (:user_id, :target_id, :created_at)',
				[
					'user_id' => $dismissal->userId,
					'target_id' => $dismissal->targetId,
					'created_at' => Time::format($dismissal->createdAt),
				],
			);

			return;
		} catch (Throwable $exception) {
			// The pair already exists: update the timestamp instead. A missing
			// table also lands here, so the update is the failure detector.
			try {
				$this->db->execute(
					'UPDATE ' . DismissedSuggestionSchema::TABLE
					. ' SET created_at = :created_at'
					. ' WHERE user_id = :user_id AND target_id = :target_id',
					[
						'created_at' => Time::format($dismissal->createdAt),
						'user_id' => $dismissal->userId,
						'target_id' => $dismissal->targetId,
					],
				);
			} catch (Throwable $updateFailure) {
				throw new DatabaseException('The dismissed suggestion could not be stored.', 0, $updateFailure);
			}
		}
	}

	public function dismissedAmong(string $userId, array $targetIds): array
	{
		$targetIds = array_values($targetIds);
		if ($targetIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = ['user_id' => $userId];
		foreach ($targetIds as $index => $targetId) {
			$name = 'target_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $targetId;
		}

		$rows = $this->db->fetchAll(
			'SELECT target_id FROM ' . DismissedSuggestionSchema::TABLE
			. ' WHERE user_id = :user_id AND target_id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);

		return array_map(static fn (array $row): string => (string) $row['target_id'], $rows);
	}
}
