<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Tagging;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * The canonical schema of photo tags.
 *
 * One row per (post, tagged account). `subject` is the lookup key — the
 * local user id for a local account, the canonical actor id for a remote
 * one — so "photos of you" is one indexed read regardless of where the
 * tagged account lives. `tagged_by` records who last wrote the list, which
 * is always the post's author but keeps the audit honest if that ever
 * changes.
 */
final class PhotoTagSchema
{
	public const TABLE = 'social_photo_tag';

	public const CREATE_TABLE = 'CREATE TABLE ' . self::TABLE . ' ('
		. ' post_id VARCHAR(64) NOT NULL,'
		. ' subject VARCHAR(512) NOT NULL,'
		. ' actor_id VARCHAR(512) NOT NULL,'
		. ' handle VARCHAR(255) NOT NULL,'
		. ' local_id VARCHAR(255) NULL,'
		. ' tagged_by VARCHAR(255) NOT NULL,'
		. ' created_at VARCHAR(20) NOT NULL,'
		. ' PRIMARY KEY (post_id, subject)'
		. ')';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			self::CREATE_TABLE,
			'CREATE INDEX ' . self::TABLE . '_subject ON ' . self::TABLE . ' (subject, created_at)',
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
			self::TABLE . '_subject',
			'subject, created_at',
		);
	}
}
