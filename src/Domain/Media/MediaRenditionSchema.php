<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * The canonical schema of the rendition table.
 *
 * One row per adaptive rung; the master playlist is derived from these rows
 * on read, so it can never drift from what is actually stored. The media
 * playlist travels as bounded TEXT: it is a few hundred bytes per rung and
 * stays readable without a blob round-trip.
 */
final class MediaRenditionSchema
{
	public const TABLE = 'social_media_rendition';

	public const CREATE_TABLE = 'CREATE TABLE ' . self::TABLE . ' ('
		. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
		. ' attachment_id VARCHAR(64) NOT NULL,'
		. ' ordinal INTEGER NOT NULL,'
		. ' storage_key VARCHAR(512) NOT NULL,'
		. ' playlist TEXT NOT NULL,'
		. ' mime_type VARCHAR(64) NOT NULL,'
		. ' width INTEGER NOT NULL,'
		. ' height INTEGER NOT NULL,'
		. ' bandwidth INTEGER NOT NULL,'
		. ' byte_size INTEGER NOT NULL,'
		. ' created_at VARCHAR(20) NOT NULL'
		. ')';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			self::CREATE_TABLE,
			'CREATE INDEX ' . self::TABLE . '_attachment ON ' . self::TABLE . ' (attachment_id, ordinal)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}

	public static function upgrade(Connection $connection): void
	{
		SchemaUpgrade::createTableIfMissing($connection, self::TABLE, self::CREATE_TABLE);
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::TABLE,
			self::TABLE . '_attachment',
			'attachment_id, ordinal',
		);
	}
}
