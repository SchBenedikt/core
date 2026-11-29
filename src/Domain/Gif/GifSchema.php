<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Gif;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * The canonical schema of the instance GIF catalog.
 *
 * `attachment_id` references the media pipeline, so catalog bytes get the
 * same sniffing, size guard and cleanup rules as post media. The catalog row
 * itself is tiny: slug, picker metadata, credit fields and the image
 * reference.
 */
final class GifSchema
{
	public const TABLE = 'social_gif';

	public const CREATE_TABLE = 'CREATE TABLE ' . self::TABLE . ' ('
		. ' slug VARCHAR(64) NOT NULL PRIMARY KEY,'
		. ' title VARCHAR(255) NOT NULL,'
		. ' attachment_id VARCHAR(64) NOT NULL,'
		. ' attribution VARCHAR(255) NULL,'
		. ' license VARCHAR(64) NULL,'
		. ' created_at VARCHAR(20) NOT NULL'
		. ')';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			self::CREATE_TABLE,
			'CREATE INDEX ' . self::TABLE . '_attachment ON ' . self::TABLE . ' (attachment_id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}

	/**
	 * Idempotent upgrade for hosts that already run the schema.
	 */
	public static function upgrade(Connection $connection): void
	{
		SchemaUpgrade::createTableIfMissing($connection, self::TABLE, self::CREATE_TABLE);
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::TABLE,
			self::TABLE . '_attachment',
			'attachment_id',
		);
	}
}
