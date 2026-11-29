<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of the peer-capability cache.
 *
 * `host` is the primary key because it is the cache key; `checked_at` is what
 * freshness and oldest-first eviction order by. `software` is nullable: a
 * peer whose NodeInfo does not name its software is still a known answer.
 */
final class PeerCapabilitySchema
{
	public const TABLE = 'social_peer_capability';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' host VARCHAR(255) NOT NULL,'
			. ' software VARCHAR(64) NULL,'
			. ' checked_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (host)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_checked ON ' . self::TABLE . ' (checked_at)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
