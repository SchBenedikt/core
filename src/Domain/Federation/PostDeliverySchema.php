<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of the post-delivery store.
 *
 * `job_id` is the primary key because it is the correlation the worker
 * reports against; `post_id` is indexed because the only read is "every
 * delivery of this post". `inbox` keeps the full URL for audit while `host`
 * is what the author-facing projection groups by.
 */
final class PostDeliverySchema
{
	public const TABLE = 'social_post_delivery';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' job_id VARCHAR(64) NOT NULL,'
			. ' post_id VARCHAR(64) NOT NULL,'
			. ' inbox VARCHAR(1024) NOT NULL,'
			. ' host VARCHAR(255) NOT NULL,'
			. ' state VARCHAR(16) NOT NULL,'
			. ' attempts INT NOT NULL DEFAULT 0,'
			. ' last_error VARCHAR(255) NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' updated_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (job_id)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_post ON ' . self::TABLE . ' (post_id)',
			'CREATE INDEX ' . self::TABLE . '_updated ON ' . self::TABLE . ' (updated_at)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
