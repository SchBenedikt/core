<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of imported remote emoji tags.
 *
 * Tags are stored per activity — the same granularity as
 * `social_remote_post_attachment` — so a `:wave:` from one origin can never
 * resolve to the image another origin advertised under the same shortcode.
 * `icon_url` is the remote identity that makes re-import idempotent;
 * `attachment_id` is the local copy cleanup and projections use.
 */
final class RemoteEmojiSchema
{
	public const TABLE = 'social_remote_emoji';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' activity_id VARCHAR(512) NOT NULL,'
			. ' name VARCHAR(128) NOT NULL,'
			. ' host VARCHAR(255) NOT NULL,'
			. ' icon_url VARCHAR(512) NOT NULL,'
			. ' attachment_id VARCHAR(64) NULL,'
			. ' position INTEGER NOT NULL,'
			. ' PRIMARY KEY (activity_id, name)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_activity ON ' . self::TABLE
			. ' (activity_id, position)',
			'CREATE INDEX ' . self::TABLE . '_attachment ON ' . self::TABLE
			. ' (attachment_id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
