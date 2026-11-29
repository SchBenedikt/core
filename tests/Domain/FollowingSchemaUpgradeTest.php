<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;
use PHPUnit\Framework\TestCase;

use function array_column;

/**
 * The upgrade path is exercised against the schema an older installation
 * actually has: a `social_following` table without the delivery columns.
 */
final class FollowingSchemaUpgradeTest extends TestCase
{
	public function testAnOlderFollowingTableGainsDeliveryColumnsIdempotently(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));

		// The pre-diagnostics shape: no delivery_* columns at all.
		$database->execute(
			'CREATE TABLE ' . FollowingSchema::TABLE . ' ('
			. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
			. ' local_user_id VARCHAR(255) NOT NULL,'
			. ' actor_id VARCHAR(255) NOT NULL,'
			. ' inbox_url VARCHAR(512) NOT NULL,'
			. ' followed_at VARCHAR(20) NOT NULL,'
			. " state VARCHAR(16) NOT NULL DEFAULT 'accepted',"
			. ' follow_activity_id VARCHAR(512) NULL'
			. ')',
		);
		$database->execute(
			'CREATE UNIQUE INDEX ' . FollowingSchema::TABLE . '_identity ON ' . FollowingSchema::TABLE
			. ' (local_user_id, actor_id)',
		);
		$database->execute(
			'INSERT INTO ' . FollowingSchema::TABLE
			. ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
			. " VALUES ('f1', 'alice', 'https://remote.example/users/bob',"
			. " 'https://remote.example/users/bob/inbox', '2026-11-11T10:00:00Z',"
			. " 'pending', 'https://social.example/follow/f1')",
		);

		FollowingSchema::upgrade($database);
		FollowingSchema::upgrade($database);

		$columns = array_column(
			$database->fetchAll('PRAGMA table_info(' . FollowingSchema::TABLE . ')'),
			'name',
		);
		foreach (['delivery_state', 'delivery_attempts', 'delivery_last_error', 'delivery_updated_at'] as $column) {
			self::assertContains($column, $columns);
		}

		// The surviving row reads as an edge whose transport was never
		// recorded — pending, no delivery — not as a fabricated outcome.
		$stored = (new PdoFollowingRepository($database))->findById('f1');
		self::assertNotNull($stored);
		self::assertSame('pending', $stored->state->value);
		self::assertNull($stored->delivery);
	}
}
