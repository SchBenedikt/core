<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Owner-scoped feed display preferences: one row per reader.
 *
 * The table is deliberately tiny — the preferences are display hints, not
 * content, so there is no history and deleting the row restores defaults.
 */
final class FeedPreferenceSchema
{
	public const TABLE = 'social_feed_preference';

	/** @return list<string> */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL PRIMARY KEY,'
			. ' hide_replies SMALLINT NOT NULL DEFAULT 1,'
			. ' hide_boosts SMALLINT NOT NULL DEFAULT 0,'
			. ' thread_sort VARCHAR(20) NOT NULL DEFAULT \'oldest\','
			. ' reply_mode VARCHAR(20) NULL,'
			. ' sources TEXT NOT NULL DEFAULT \'["local","remote"]\','
			. ' languages TEXT NOT NULL DEFAULT \'[]\','
			. ' updated_at VARCHAR(20) NOT NULL'
			. ')',
		];
	}

	/**
	 * Columns an existing installation has to add. The default keeps every
	 * stored row reading as the historical oldest-first order.
	 *
	 * @return list<string>
	 */
	public static function upgradeStatements(): array
	{
		return [
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN thread_sort VARCHAR(20) NOT NULL DEFAULT \'oldest\'',
			// NULL keeps rows written before reply modes existed on the legacy
			// derivation: the reader falls back to hide_replies.
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN reply_mode VARCHAR(20) NULL',
			// JSON lists; the defaults reproduce the historical show-everything
			// behaviour for rows written before the filters existed.
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN sources TEXT NOT NULL DEFAULT \'["local","remote"]\'',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN languages TEXT NOT NULL DEFAULT \'[]\'',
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

		SchemaUpgrade::addColumnIfMissing(
			$connection,
			self::TABLE,
			'thread_sort',
			'VARCHAR(20) NOT NULL DEFAULT \'oldest\'',
		);
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			self::TABLE,
			'reply_mode',
			'VARCHAR(20) NULL',
		);
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			self::TABLE,
			'sources',
			'TEXT NOT NULL DEFAULT \'["local","remote"]\'',
		);
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			self::TABLE,
			'languages',
			'TEXT NOT NULL DEFAULT \'[]\'',
		);
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
