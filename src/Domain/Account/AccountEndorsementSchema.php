<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of public account endorsements.
 *
 * The surrogate id gives each endorsement a stable identity; the unique
 * `(owner, target)` key is the idempotency boundary so featuring twice keeps
 * the original row. The owner-first index serves the newest-first list.
 */
final class AccountEndorsementSchema
{
	public const TABLE = 'social_account_endorsement';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' id VARCHAR(64) NOT NULL,'
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' target_id VARCHAR(512) NOT NULL,'
			. ' endorsed_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (id)'
			. ')',
			'CREATE UNIQUE INDEX ' . self::TABLE . '_owner_target ON ' . self::TABLE
			. ' (user_id, target_id)',
			'CREATE INDEX ' . self::TABLE . '_owner_list ON ' . self::TABLE
			. ' (user_id, endorsed_at, id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
