<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * The canonical schema of team accounts and delegated publishing.
 *
 * Four tables, one capability: `social_team_account` is the shared actor
 * identity, `social_team_membership` the live, revocable roster,
 * `social_team_audit` the append-only decision trail and
 * `social_post_delegation` the preserved human author of a post the team
 * actor published. The audit and delegation tables are what make "who could
 * post as the team" answerable after a membership is gone.
 */
final class TeamSchema
{
	public const ACCOUNT_TABLE = 'social_team_account';

	public const MEMBERSHIP_TABLE = 'social_team_membership';

	public const AUDIT_TABLE = 'social_team_audit';

	public const DELEGATION_TABLE = 'social_post_delegation';

	public const CREATE_ACCOUNT_TABLE = 'CREATE TABLE ' . self::ACCOUNT_TABLE . ' ('
		. ' id VARCHAR(255) NOT NULL PRIMARY KEY,'
		. ' display_name VARCHAR(255) NOT NULL,'
		. ' summary VARCHAR(5000) NOT NULL DEFAULT \'\','
		. ' avatar_url VARCHAR(512) NULL,'
		. ' header_url VARCHAR(512) NULL,'
		. ' created_at VARCHAR(20) NOT NULL'
		. ')';

	public const CREATE_MEMBERSHIP_TABLE = 'CREATE TABLE ' . self::MEMBERSHIP_TABLE . ' ('
		. ' team_id VARCHAR(255) NOT NULL,'
		. ' user_id VARCHAR(255) NOT NULL,'
		. ' role VARCHAR(16) NOT NULL,'
		. ' joined_at VARCHAR(20) NOT NULL,'
		. ' PRIMARY KEY (team_id, user_id)'
		. ')';

	public const CREATE_AUDIT_TABLE = 'CREATE TABLE ' . self::AUDIT_TABLE . ' ('
		. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
		. ' team_id VARCHAR(255) NOT NULL,'
		. ' subject_user_id VARCHAR(255) NOT NULL,'
		. ' actor_user_id VARCHAR(255) NOT NULL,'
		. ' action VARCHAR(32) NOT NULL,'
		. ' created_at VARCHAR(20) NOT NULL'
		. ')';

	public const CREATE_DELEGATION_TABLE = 'CREATE TABLE ' . self::DELEGATION_TABLE . ' ('
		. ' post_id VARCHAR(64) NOT NULL PRIMARY KEY,'
		. ' team_id VARCHAR(255) NOT NULL,'
		. ' user_id VARCHAR(255) NOT NULL,'
		. ' created_at VARCHAR(20) NOT NULL'
		. ')';

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			self::CREATE_ACCOUNT_TABLE,
			self::CREATE_MEMBERSHIP_TABLE,
			'CREATE INDEX ' . self::MEMBERSHIP_TABLE . '_user ON ' . self::MEMBERSHIP_TABLE . ' (user_id)',
			self::CREATE_AUDIT_TABLE,
			'CREATE INDEX ' . self::AUDIT_TABLE . '_team ON ' . self::AUDIT_TABLE . ' (team_id, created_at)',
			self::CREATE_DELEGATION_TABLE,
			'CREATE INDEX ' . self::DELEGATION_TABLE . '_team ON ' . self::DELEGATION_TABLE . ' (team_id)',
			'CREATE INDEX ' . self::DELEGATION_TABLE . '_user ON ' . self::DELEGATION_TABLE . ' (user_id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}

	/**
	 * Idempotent upgrade for hosts that already run the schema.
	 */
	public static function upgrade(Connection $connection): void
	{
		SchemaUpgrade::createTableIfMissing($connection, self::ACCOUNT_TABLE, self::CREATE_ACCOUNT_TABLE);
		SchemaUpgrade::createTableIfMissing($connection, self::MEMBERSHIP_TABLE, self::CREATE_MEMBERSHIP_TABLE);
		SchemaUpgrade::createTableIfMissing($connection, self::AUDIT_TABLE, self::CREATE_AUDIT_TABLE);
		SchemaUpgrade::createTableIfMissing($connection, self::DELEGATION_TABLE, self::CREATE_DELEGATION_TABLE);

		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::MEMBERSHIP_TABLE,
			self::MEMBERSHIP_TABLE . '_user',
			'user_id',
		);
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::AUDIT_TABLE,
			self::AUDIT_TABLE . '_team',
			'team_id, created_at',
		);
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::DELEGATION_TABLE,
			self::DELEGATION_TABLE . '_team',
			'team_id',
		);
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::DELEGATION_TABLE,
			self::DELEGATION_TABLE . '_user',
			'user_id',
		);
	}
}
