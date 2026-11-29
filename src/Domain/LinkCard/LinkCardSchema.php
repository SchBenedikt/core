<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Cards live in their own table so post reads never pay for preview data
 * they do not show, and so erasure can drop them with the post's children.
 */
final class LinkCardSchema
{
	public const TABLE = 'social_link_card';

	public const CREATE_TABLE = 'CREATE TABLE ' . self::TABLE . ' ('
		. ' post_id VARCHAR(64) NOT NULL,'
		. ' revision INTEGER NOT NULL,'
		. ' url VARCHAR(2048) NOT NULL,'
		. ' title VARCHAR(500) NULL,'
		. ' description VARCHAR(2000) NULL,'
		. ' image_attachment_id VARCHAR(64) NULL,'
		. ' fetched_at VARCHAR(20) NOT NULL,'
		. ' PRIMARY KEY (post_id, revision, url)'
		. ')';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			self::CREATE_TABLE,
			'CREATE INDEX ' . self::TABLE . '_image ON ' . self::TABLE . ' (image_attachment_id)',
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
			self::TABLE . '_image',
			'image_attachment_id',
		);
	}
}
