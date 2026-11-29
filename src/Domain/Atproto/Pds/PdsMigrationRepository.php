<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * Durable PDS account-migration checkpoints.
 *
 * The step and checkpoint live on the row so an interrupted migration resumes
 * from the database. Lookups are scoped to the owning local account; a
 * migration id alone never authorizes access.
 */
interface PdsMigrationRepository
{
	public function insert(PdsMigration $migration): void;

	public function find(string $id): ?PdsMigration;

	/**
	 * @return list<PdsMigration> newest first
	 */
	public function listForUser(string $localUserId): array;

	/**
	 * The newest non-terminal migration for a DID and direction, if any.
	 */
	public function findActiveForDid(string $did, PdsMigrationDirection $direction): ?PdsMigration;

	public function save(PdsMigration $migration): void;
}
