<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventSchema;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoPendingEventRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoAtprotoPendingEventRepositoryTest extends AtprotoPendingEventRepositoryTestCase
{
	private AtprotoPendingEventRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		AtprotoPendingEventSchema::create($connection);
		$this->repository = new PdoAtprotoPendingEventRepository($connection);
	}

	protected function repository(): AtprotoPendingEventRepository
	{
		return $this->repository;
	}
}
