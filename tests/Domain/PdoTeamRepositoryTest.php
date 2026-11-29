<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Team\PdoTeamRepository;
use AlohaSocial\Core\Domain\Team\TeamRepository;
use AlohaSocial\Core\Domain\Team\TeamSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoTeamRepositoryTest extends TeamRepositoryTestCase
{
	private TeamRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		TeamSchema::create($connection);

		$this->repository = new PdoTeamRepository($connection);
	}

	protected function repository(): TeamRepository
	{
		return $this->repository;
	}
}
