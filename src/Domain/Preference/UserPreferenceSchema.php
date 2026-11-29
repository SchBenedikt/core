<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Preference;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use PDOException;
use Throwable;

/**
 * Owner-scoped account preferences: one row per reader.
 *
 * The table is deliberately tiny — the preferences are choices, not
 * content, so there is no history and deleting the row restores defaults.
 * Nullable columns mean "no explicit choice": a null posting default defers
 * to the account and a null media choice defers to the instance.
 */
final class UserPreferenceSchema
{
	public const TABLE = 'social_user_preference';

	/** @return list<string> */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL PRIMARY KEY,'
			. ' posting_visibility VARCHAR(16) NULL,'
			. ' posting_language VARCHAR(35) NULL,'
			. ' posting_sensitive SMALLINT NOT NULL DEFAULT 0,'
			. ' media_choice VARCHAR(16) NULL,'
			. ' hide_ai SMALLINT NOT NULL DEFAULT 0,'
			. ' hide_counts SMALLINT NOT NULL DEFAULT 1,'
			. ' updated_at VARCHAR(20) NOT NULL'
			. ')',
		];
	}

	/**
	 * Columns an existing installation has to add. Every column is additive
	 * and nullable or defaulted, so the upgrade keeps each stored row
	 * readable: a row written before a column existed simply defers to the
	 * same defaults a missing row would.
	 *
	 * @return list<string>
	 */
	public static function upgradeStatements(): array
	{
		return [
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN posting_visibility VARCHAR(16) NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN posting_language VARCHAR(35) NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN posting_sensitive SMALLINT NOT NULL DEFAULT 0',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN media_choice VARCHAR(16) NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN hide_ai SMALLINT NOT NULL DEFAULT 0',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN hide_counts SMALLINT NOT NULL DEFAULT 1',
		];
	}

	/**
	 * Brings an existing installation's table forward, idempotently.
	 */
	public static function upgrade(Connection $connection): void
	{
		if (!SchemaUpgrade::tableExists($connection, self::TABLE)) {
			self::create($connection);

			return;
		}

		SchemaUpgrade::addColumnIfMissing($connection, self::TABLE, 'posting_visibility', 'VARCHAR(16) NULL');
		SchemaUpgrade::addColumnIfMissing($connection, self::TABLE, 'posting_language', 'VARCHAR(35) NULL');
		SchemaUpgrade::addColumnIfMissing($connection, self::TABLE, 'posting_sensitive', 'SMALLINT NOT NULL DEFAULT 0');
		SchemaUpgrade::addColumnIfMissing($connection, self::TABLE, 'media_choice', 'VARCHAR(16) NULL');
		SchemaUpgrade::addColumnIfMissing($connection, self::TABLE, 'hide_ai', 'SMALLINT NOT NULL DEFAULT 0');
		SchemaUpgrade::addColumnIfMissing($connection, self::TABLE, 'hide_counts', 'SMALLINT NOT NULL DEFAULT 1');
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
