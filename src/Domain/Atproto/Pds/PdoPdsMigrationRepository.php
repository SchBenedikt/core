<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use PDOException;

/**
 * The migration-checkpoint store in SQL.
 *
 * The checkpoint is JSON text replaced as one row update, so a step's progress
 * is either fully visible or not at all; a retry reads exactly what the last
 * completed step wrote.
 */
final class PdoPdsMigrationRepository implements PdsMigrationRepository
{
	private const COLUMNS = 'id, direction, local_user_id, did, handle, peer, state,'
		. ' step, checkpoint, confirmed_at, last_error, created_at, updated_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function insert(PdsMigration $migration): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . PdsMigrationSchema::TABLE
				. ' (' . self::COLUMNS . ') VALUES ('
				. ':id, :direction, :local_user_id, :did, :handle, :peer, :state,'
				. ' :step, :checkpoint, :confirmed_at, :last_error, :created_at, :updated_at)',
				$this->parameters($migration),
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('The PDS migration could not be stored.', 0, $exception);
		}
	}

	public function find(string $id): ?PdsMigration
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . PdsMigrationSchema::TABLE . ' WHERE id = :id',
			['id' => $id],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function listForUser(string $localUserId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . PdsMigrationSchema::TABLE
			. ' WHERE local_user_id = :user ORDER BY created_at DESC, id DESC',
			['user' => $localUserId],
		);

		return array_map(fn (array $row): PdsMigration => $this->hydrate($row), $rows);
	}

	public function findActiveForDid(string $did, PdsMigrationDirection $direction): ?PdsMigration
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . PdsMigrationSchema::TABLE
			. ' WHERE did = :did AND direction = :direction AND state NOT IN (:completed, :cancelled)'
			. ' ORDER BY created_at DESC, id DESC LIMIT 1',
			[
				'did' => $did,
				'direction' => $direction->value,
				'completed' => PdsMigrationState::Completed->value,
				'cancelled' => PdsMigrationState::Cancelled->value,
			],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function save(PdsMigration $migration): void
	{
		$this->db->execute(
			'UPDATE ' . PdsMigrationSchema::TABLE . ' SET'
			. ' direction = :direction, local_user_id = :local_user_id, did = :did,'
			. ' handle = :handle, peer = :peer, state = :state, step = :step,'
			. ' checkpoint = :checkpoint, confirmed_at = :confirmed_at,'
			. ' last_error = :last_error, created_at = :created_at, updated_at = :updated_at'
			. ' WHERE id = :id',
			$this->parameters($migration),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parameters(PdsMigration $migration): array
	{
		return [
			'id' => $migration->id,
			'direction' => $migration->direction->value,
			'local_user_id' => $migration->localUserId,
			'did' => $migration->did,
			'handle' => $migration->handle,
			'peer' => $migration->peer,
			'state' => $migration->state->value,
			'step' => $migration->step,
			'checkpoint' => json_encode($migration->checkpoint, JSON_THROW_ON_ERROR),
			'confirmed_at' => $migration->confirmedAt,
			'last_error' => $migration->lastError,
			'created_at' => $migration->createdAt,
			'updated_at' => $migration->updatedAt,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): PdsMigration
	{
		$checkpoint = json_decode((string) ($row['checkpoint'] ?? '{}'), true);

		return new PdsMigration(
			id: (string) $row['id'],
			direction: PdsMigrationDirection::from((string) $row['direction']),
			localUserId: (string) $row['local_user_id'],
			did: (string) $row['did'],
			handle: (string) ($row['handle'] ?? ''),
			peer: (string) ($row['peer'] ?? ''),
			state: PdsMigrationState::from((string) $row['state']),
			step: (string) $row['step'],
			checkpoint: is_array($checkpoint) ? $checkpoint : [],
			confirmedAt: $row['confirmed_at'] === null ? null : (string) $row['confirmed_at'],
			lastError: $row['last_error'] === null ? null : (string) $row['last_error'],
			createdAt: (string) $row['created_at'],
			updatedAt: (string) $row['updated_at'],
		);
	}
}
