<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerSchema;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoLabelerRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoAtprotoLabelerRepositoryTest extends AtprotoLabelerRepositoryTestCase
{
	private AtprotoLabelerRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		AtprotoLabelerSchema::create($connection);
		$this->repository = new PdoAtprotoLabelerRepository($connection);
	}

	protected function repository(): AtprotoLabelerRepository
	{
		return $this->repository;
	}
}
