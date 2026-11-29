<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * The canonical schema of the interaction-delivery store.
 *
 * `job_id` is the primary key because it is the correlation the worker
 * reports against. `subject_id` is indexed for the per-account read and
 * `object_id` for the per-remote-object read; `host` is derived from the
 * inbox URL once at record time so reads never parse it again.
 */
final class InteractionDeliverySchema
{
	public const TABLE = 'social_interaction_delivery';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' job_id VARCHAR(64) NOT NULL,'
			. ' subject_id VARCHAR(64) NOT NULL,'
			. ' actor_id VARCHAR(512) NOT NULL,'
			. ' object_id VARCHAR(512) NOT NULL,'
			. ' activity_id VARCHAR(512) NOT NULL,'
			. ' activity_type VARCHAR(32) NOT NULL,'
			. ' inbox VARCHAR(1024) NOT NULL,'
			. ' host VARCHAR(255) NOT NULL,'
			. ' state VARCHAR(16) NOT NULL,'
			. ' attempts INT NOT NULL DEFAULT 0,'
			. ' last_error VARCHAR(255) NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' updated_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (job_id)'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_subject ON ' . self::TABLE . ' (subject_id)',
			'CREATE INDEX ' . self::TABLE . '_updated ON ' . self::TABLE . ' (updated_at)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
