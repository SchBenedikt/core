<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * The canonical schema of the remote-backfill checkpoint store.
 *
 * One row per actor (`actor_id` is the primary key), so scheduling the same
 * actor twice can never fork the cursor. `page_url`/`embedded`/`item_offset`
 * together are the {@see RemoteBackfillCursor}; a NULL `page_url` means the
 * run has not started. Counters accumulate across batches for the final
 * report; `last_error` keeps the stable `RemoteBackfillException` reason of
 * a failed run.
 */
final class RemoteBackfillCheckpointSchema
{
	public const TABLE = 'social_remote_backfill_checkpoint';

	private const ACTOR_DEFINITION = 'VARCHAR(512) NOT NULL';

	private const URL_DEFINITION = 'VARCHAR(2048) NOT NULL';

	private const NULLABLE_URL_DEFINITION = 'VARCHAR(2048) NULL';

	private const STATE_DEFINITION = 'VARCHAR(16) NOT NULL';

	private const SMALLINT_DEFINITION = 'SMALLINT NOT NULL';

	private const INTEGER_DEFINITION = 'INTEGER NOT NULL';

	private const ERROR_DEFINITION = 'VARCHAR(200) NULL';

	private const TIMESTAMP_DEFINITION = 'VARCHAR(20) NOT NULL';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' actor_id ' . self::ACTOR_DEFINITION . ' PRIMARY KEY,'
			. ' outbox_url ' . self::URL_DEFINITION . ','
			. ' state ' . self::STATE_DEFINITION . ','
			. ' page_url ' . self::NULLABLE_URL_DEFINITION . ','
			. ' embedded ' . self::SMALLINT_DEFINITION . ','
			. ' item_offset ' . self::INTEGER_DEFINITION . ','
			. ' max_items ' . self::INTEGER_DEFINITION . ','
			. ' max_pages ' . self::INTEGER_DEFINITION . ','
			. ' pages ' . self::INTEGER_DEFINITION . ','
			. ' items ' . self::INTEGER_DEFINITION . ','
			. ' stored ' . self::INTEGER_DEFINITION . ','
			. ' duplicates ' . self::INTEGER_DEFINITION . ','
			. ' skipped ' . self::INTEGER_DEFINITION . ','
			. ' last_error ' . self::ERROR_DEFINITION . ','
			. ' created_at ' . self::TIMESTAMP_DEFINITION . ','
			. ' updated_at ' . self::TIMESTAMP_DEFINITION
			. ')',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}

	/**
	 * Creates the table when the host has not run the schema yet. The table
	 * is new, so there is nothing to alter; the guard keeps a retried
	 * migration idempotent.
	 */
	public static function upgrade(Connection $connection): void
	{
		if (!SchemaUpgrade::tableExists($connection, self::TABLE)) {
			self::create($connection);
		}
	}
}
