<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDOException;
use Throwable;

/**
 * Account notes in SQL.
 *
 * Every statement leads with the owner id, so a guessed target cannot read
 * or change another account's notes. Saving keeps the original `created_at`
 * through an update-or-insert upsert, which avoids vendor-specific
 * ON CONFLICT syntax.
 */
final class PdoAccountNoteRepository implements AccountNoteRepository
{
	private const COLUMNS = 'user_id, target_id, comment, created_at, updated_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function save(AccountNote $note): void
	{
		$parameters = [
			'user_id' => $note->userId,
			'target_id' => $note->targetId,
			'comment' => $note->comment,
			'created_at' => Time::format($note->createdAt),
			'updated_at' => Time::format($note->updatedAt),
		];

		try {
			$this->db->execute(
				'INSERT INTO ' . AccountNoteSchema::TABLE . ' (' . self::COLUMNS . ')'
				. ' VALUES (:user_id, :target_id, :comment, :created_at, :updated_at)'
				. ' ON CONFLICT (user_id, target_id) DO UPDATE SET'
				. ' comment = excluded.comment, updated_at = excluded.updated_at',
				$parameters,
			);

			return;
		} catch (Throwable) {
			// SQLite and PostgreSQL accept ON CONFLICT; MySQL needs the
			// update-or-insert fallback below.
		}

		try {
			$updated = $this->db->execute(
				'UPDATE ' . AccountNoteSchema::TABLE
				. ' SET comment = :comment, updated_at = :updated_at'
				. ' WHERE user_id = :user_id AND target_id = :target_id',
				$parameters,
			);

			if ($updated === 0) {
				$this->db->execute(
					'INSERT INTO ' . AccountNoteSchema::TABLE . ' (' . self::COLUMNS . ')'
					. ' VALUES (:user_id, :target_id, :comment, :created_at, :updated_at)',
					$parameters,
				);
			}
		} catch (Throwable $exception) {
			throw new DatabaseException('The account note could not be stored.', 0, $exception);
		}
	}

	public function find(string $userId, string $targetId): ?AccountNote
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . AccountNoteSchema::TABLE
				. ' WHERE user_id = :user_id AND target_id = :target_id',
				['user_id' => $userId, 'target_id' => $targetId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('The account note could not be read.', 0, $exception);
		}

		return $row === null ? null : $this->hydrate($row);
	}

	public function remove(string $userId, string $targetId): bool
	{
		try {
			return $this->db->execute(
				'DELETE FROM ' . AccountNoteSchema::TABLE
				. ' WHERE user_id = :user_id AND target_id = :target_id',
				['user_id' => $userId, 'target_id' => $targetId],
			) > 0;
		} catch (PDOException $exception) {
			throw new DatabaseException('The account note could not be removed.', 0, $exception);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): AccountNote
	{
		return new AccountNote(
			userId: (string) $row['user_id'],
			targetId: (string) $row['target_id'],
			comment: (string) $row['comment'],
			createdAt: Time::parse((string) $row['created_at']),
			updatedAt: Time::parse((string) $row['updated_at']),
		);
	}
}
