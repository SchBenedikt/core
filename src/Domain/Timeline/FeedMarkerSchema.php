<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Platform\Db\Connection;

/** Schema for private, per-account feed read anchors. */
final class FeedMarkerSchema
{
	public const TABLE = 'social_feed_marker';

	/** @return list<string> */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' id VARCHAR(80) NOT NULL PRIMARY KEY,'
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' feed VARCHAR(64) NOT NULL,'
			. ' anchor_post_id VARCHAR(512) NOT NULL,'
			. ' anchor_at VARCHAR(32) NOT NULL,'
			. ' updated_at VARCHAR(32) NOT NULL'
			. ')',
			'CREATE UNIQUE INDEX ' . self::TABLE . '_pair ON ' . self::TABLE . ' (user_id, feed)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
