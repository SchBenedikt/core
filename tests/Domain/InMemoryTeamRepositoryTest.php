<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Team\InMemoryTeamRepository;
use AlohaSocial\Core\Domain\Team\TeamRepository;

final class InMemoryTeamRepositoryTest extends TeamRepositoryTestCase
{
	private TeamRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryTeamRepository();
	}

	protected function repository(): TeamRepository
	{
		return $this->repository;
	}
}
