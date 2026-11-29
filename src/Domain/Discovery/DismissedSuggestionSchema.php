<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of per-reader dismissed account suggestions.
 *
 * The composite primary key is the idempotency boundary and supports an
 * upsert. The user index serves the candidate-intersection lookup.
 */
final class DismissedSuggestionSchema
{
	public const TABLE = 'social_suggestion_dismissal';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' target_id VARCHAR(512) NOT NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (user_id, target_id)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_user ON ' . self::TABLE . ' (user_id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
