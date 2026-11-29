<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomainSchema;
use AlohaSocial\Core\Domain\Federation\PdoHiddenDomainRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoHiddenDomainRepositoryTest extends HiddenDomainRepositoryTestCase
{
	private HiddenDomainRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		HiddenDomainSchema::create($connection);

		$this->repository = new PdoHiddenDomainRepository($connection);
	}

	protected function repository(): HiddenDomainRepository
	{
		return $this->repository;
	}
}
