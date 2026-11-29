<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of reply-request grants.
 *
 * Grant ids are derived from the target and reply object, so one authorized
 * reply has one row. The author id is stored so account erasure removes the
 * grants of the posts it issued them for.
 */
final class ReplyGrantSchema
{
	public const TABLE = 'social_reply_grant';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
			. ' target_object_id VARCHAR(1024) NOT NULL,'
			. ' reply_object_id VARCHAR(1024) NOT NULL,'
			. ' reply_actor_id VARCHAR(255) NOT NULL,'
			. ' author_id VARCHAR(255) NOT NULL,'
			. ' created_at VARCHAR(20) NOT NULL'
			. ')',
			'CREATE UNIQUE INDEX ' . self::TABLE . '_reply ON ' . self::TABLE . ' (reply_object_id)',
			'CREATE INDEX ' . self::TABLE . '_target ON ' . self::TABLE . ' (target_object_id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
