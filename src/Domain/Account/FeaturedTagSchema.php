<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of public featured hashtags.
 *
 * The composite primary key is the idempotency boundary, so featuring the
 * same tag twice keeps the original timestamp. The profile-order index
 * serves the unpaged profile read.
 */
final class FeaturedTagSchema
{
	public const TABLE = 'social_featured_tag';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' hashtag VARCHAR(100) NOT NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (user_id, hashtag)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_profile ON ' . self::TABLE
			. ' (user_id, created_at, hashtag)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
