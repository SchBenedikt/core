<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Platform\Db\Connection;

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
			. ' updated_at VARCHAR(20) NOT NULL'
			. ')',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
