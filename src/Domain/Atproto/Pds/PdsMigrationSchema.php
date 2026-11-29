<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Durable state of AT Protocol account migrations.
 *
 * One row per migration attempt; the checkpoint JSON carries the resumable
 * progress so a worker that dies mid-move continues from the database rather
 * than a process-local cursor. The table is scoped by the local account; the
 * DID column serves duplicate-move lookups.
 */
final class PdsMigrationSchema
{
	public const TABLE = 'social_pds_migration';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
			. ' direction VARCHAR(16) NOT NULL,'
			. ' local_user_id VARCHAR(255) NOT NULL,'
			. ' did VARCHAR(255) NOT NULL,'
			. ' handle VARCHAR(253) NOT NULL DEFAULT \'\','
			. ' peer VARCHAR(512) NOT NULL DEFAULT \'\','
			. ' state VARCHAR(32) NOT NULL,'
			. ' step VARCHAR(64) NOT NULL,'
			. ' checkpoint TEXT NOT NULL,'
			. ' confirmed_at VARCHAR(20) NULL,'
			. ' last_error TEXT NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' updated_at VARCHAR(20) NOT NULL'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_user ON ' . self::TABLE . ' (local_user_id, state)',
			'CREATE INDEX ' . self::TABLE . '_did ON ' . self::TABLE . ' (did, direction, state)',
		];
	}

	/**
	 * Statements that can be applied to an installation created before
	 * migrations existed.
	 *
	 * @return list<string>
	 */
	public static function upgradeStatements(): array
	{
		return [
			'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
			. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
			. ' direction VARCHAR(16) NOT NULL,'
			. ' local_user_id VARCHAR(255) NOT NULL,'
			. ' did VARCHAR(255) NOT NULL,'
			. ' handle VARCHAR(253) NOT NULL DEFAULT \'\','
			. ' peer VARCHAR(512) NOT NULL DEFAULT \'\','
			. ' state VARCHAR(32) NOT NULL,'
			. ' step VARCHAR(64) NOT NULL,'
			. ' checkpoint TEXT NOT NULL,'
			. ' confirmed_at VARCHAR(20) NULL,'
			. ' last_error TEXT NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' updated_at VARCHAR(20) NOT NULL'
			. ')',
			'CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_user ON ' . self::TABLE . ' (local_user_id, state)',
			'CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_did ON ' . self::TABLE . ' (did, direction, state)',
		];
	}

	public static function upgrade(Connection $connection): void
	{
		foreach (self::upgradeStatements() as $statement) {
			$connection->execute($statement);
		}
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
