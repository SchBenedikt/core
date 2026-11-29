<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of the peer-reported engagement cache.
 *
 * `object_id` is the primary key because it is the cache key; `fetched_at`
 * is what freshness and oldest-first eviction order by. Both counts are
 * nullable: a peer that reports likes but no boost total is still a known
 * answer, and an all-null row records "checked, the peer reports nothing".
 */
final class RemoteEngagementTotalsSchema
{
	public const TABLE = 'social_remote_engagement_totals';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' object_id VARCHAR(512) NOT NULL,'
			. ' likes BIGINT NULL,'
			. ' boosts BIGINT NULL,'
			. ' fetched_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (object_id)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_fetched ON ' . self::TABLE . ' (fetched_at)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
