<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The pending destructive-hint queue: one row per `(source, kind, subject)`.
 */
final class AtprotoPendingEventSchema
{
	public const TABLE = 'social_atproto_pending_event';

	/** @return list<string> */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' source VARCHAR(64) NOT NULL,'
			. ' kind VARCHAR(24) NOT NULL,'
			. ' subject VARCHAR(600) NOT NULL,'
			. ' did VARCHAR(512) NOT NULL,'
			. ' collection VARCHAR(128) NULL,'
			. ' rkey VARCHAR(512) NULL,'
			. ' uri VARCHAR(512) NULL,'
			. ' cid VARCHAR(256) NULL,'
			. ' attempts INT NOT NULL DEFAULT 0,'
			. ' received_at VARCHAR(20) NOT NULL,'
			. ' last_attempt_at VARCHAR(20) NULL,'
			. ' PRIMARY KEY (source, kind, subject)'
			. ')',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
