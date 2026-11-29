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
use PDOException;

use function array_map;

/**
 * Account endorsements in SQL.
 *
 * Every statement includes the owner, so a guessed target cannot read or
 * change another account's endorsements. The unique `(owner, target)` key is
 * the idempotency boundary; a duplicate insert is reported as a no-op only
 * after the row is confirmed to exist.
 */
final class PdoAccountEndorsementRepository implements AccountEndorsementRepository
{
	private const COLUMNS = 'id, user_id, target_id, endorsed_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function endorse(AccountEndorsement $endorsement): bool
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . AccountEndorsementSchema::TABLE . ' (' . self::COLUMNS . ')'
				. ' VALUES (:id, :user_id, :target_id, :endorsed_at)',
				[
					'id' => $endorsement->id,
					'user_id' => $endorsement->userId,
					'target_id' => $endorsement->targetId,
					'endorsed_at' => Time::format($endorsement->endorsedAt),
				],
			);

			return true;
		} catch (PDOException $exception) {
			if ($this->find($endorsement->userId, $endorsement->targetId) !== null) {
				return false;
			}

			throw new DatabaseException('The account endorsement could not be stored.', 0, $exception);
		}
	}

	public function unendorse(string $userId, string $targetId): bool
	{
		try {
			return $this->db->execute(
				'DELETE FROM ' . AccountEndorsementSchema::TABLE
				. ' WHERE user_id = :user_id AND target_id = :target_id',
				['user_id' => $userId, 'target_id' => $targetId],
			) > 0;
		} catch (PDOException $exception) {
			throw new DatabaseException('The account endorsement could not be removed.', 0, $exception);
		}
	}

	public function find(string $userId, string $targetId): ?AccountEndorsement
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . AccountEndorsementSchema::TABLE
				. ' WHERE user_id = :user_id AND target_id = :target_id',
				['user_id' => $userId, 'target_id' => $targetId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('The account endorsement could not be read.', 0, $exception);
		}

		return $row === null ? null : $this->hydrate($row);
	}

	public function isEndorsed(string $userId, string $targetId): bool
	{
		try {
			return (int) $this->db->fetchValue(
				'SELECT COUNT(*) FROM ' . AccountEndorsementSchema::TABLE
				. ' WHERE user_id = :user_id AND target_id = :target_id',
				['user_id' => $userId, 'target_id' => $targetId],
			) > 0;
		} catch (PDOException $exception) {
			throw new DatabaseException('The account endorsement could not be read.', 0, $exception);
		}
	}

	public function list(string $userId, int $limit, int $offset): array
	{
		try {
			$rows = $this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . AccountEndorsementSchema::TABLE
				. ' WHERE user_id = :user_id ORDER BY endorsed_at DESC, id DESC'
				. ' LIMIT :limit OFFSET :offset',
				['user_id' => $userId, 'limit' => $limit, 'offset' => $offset],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('The account endorsements could not be read.', 0, $exception);
		}

		return array_map(
			fn (array $row): AccountEndorsement => $this->hydrate($row),
			$rows,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): AccountEndorsement
	{
		return new AccountEndorsement(
			id: (string) $row['id'],
			userId: (string) $row['user_id'],
			targetId: (string) $row['target_id'],
			endorsedAt: Time::parse((string) $row['endorsed_at']),
		);
	}
}
