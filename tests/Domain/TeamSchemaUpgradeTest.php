<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Team\PdoTeamRepository;
use AlohaSocial\Core\Domain\Team\TeamMembership;
use AlohaSocial\Core\Domain\Team\TeamRole;
use AlohaSocial\Core\Domain\Team\TeamSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade path creates every team table on an installation that has
 * none of them, and running it twice changes nothing.
 */
final class TeamSchemaUpgradeTest extends TestCase
{
	public function testUpgradeCreatesTheTeamSchemaIdempotently(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));

		TeamSchema::upgrade($database);
		TeamSchema::upgrade($database);

		$tables = array_column(
			$database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"),
			'name',
		);
		foreach ([
			TeamSchema::ACCOUNT_TABLE,
			TeamSchema::MEMBERSHIP_TABLE,
			TeamSchema::AUDIT_TABLE,
			TeamSchema::DELEGATION_TABLE,
		] as $table) {
			self::assertContains($table, $tables);
		}

		// The upgraded schema is usable by the repository, not just present.
		$repository = new PdoTeamRepository($database);
		$repository->saveMembership(new TeamMembership(
			'marketing',
			'alice',
			TeamRole::Owner,
			Time::parse('2026-11-11T10:00:00Z'),
		));

		self::assertSame(TeamRole::Owner, $repository->findMembership('marketing', 'alice')?->role);
	}
}
