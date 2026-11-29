<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

use AlohaSocial\Core\Platform\Db\DatabaseException;

/**
 * Migration checkpoints in memory, for tests and the demo.
 *
 * It mirrors the SQL repository's id primary key, per-user listing and
 * active-by-DID lookup so a test can exercise resume and duplicate handling
 * without a database.
 */
final class InMemoryPdsMigrationRepository implements PdsMigrationRepository
{
	/**
	 * @var array<string, PdsMigration>
	 */
	private array $migrations = [];

	public function insert(PdsMigration $migration): void
	{
		if (isset($this->migrations[$migration->id])) {
			throw new DatabaseException('The PDS migration id is already stored.');
		}

		$this->migrations[$migration->id] = $migration;
	}

	public function find(string $id): ?PdsMigration
	{
		return $this->migrations[$id] ?? null;
	}

	public function listForUser(string $localUserId): array
	{
		$matches = [];
		foreach ($this->migrations as $migration) {
			if ($migration->localUserId === $localUserId) {
				$matches[] = $migration;
			}
		}

		usort(
			$matches,
			static fn (PdsMigration $left, PdsMigration $right): int => strcmp($right->createdAt, $left->createdAt)
				?: strcmp($right->id, $left->id),
		);

		return $matches;
	}

	public function findActiveForDid(string $did, PdsMigrationDirection $direction): ?PdsMigration
	{
		$match = null;
		foreach ($this->migrations as $migration) {
			if ($migration->did !== $did || $migration->direction !== $direction || $migration->isTerminal()) {
				continue;
			}

			if ($match === null || $migration->createdAt > $match->createdAt) {
				$match = $migration;
			}
		}

		return $match;
	}

	public function save(PdsMigration $migration): void
	{
		$this->migrations[$migration->id] = $migration;
	}
}
