<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of private per-user domain hides.
 *
 * The composite primary key is the idempotency boundary and supports an
 * upsert. The user index serves the newest-first hide list and its cursor.
 */
final class HiddenDomainSchema
{
	public const TABLE = 'social_domain_hide';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' domain VARCHAR(253) NOT NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (user_id, domain)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_user ON ' . self::TABLE
			. ' (user_id, created_at, domain)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
