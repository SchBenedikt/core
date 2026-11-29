<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\AccountEndorsementRepository;
use AlohaSocial\Core\Domain\Account\AccountEndorsementSchema;
use AlohaSocial\Core\Domain\Account\PdoAccountEndorsementRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoAccountEndorsementRepositoryTest extends AccountEndorsementRepositoryTestCase
{
	private AccountEndorsementRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		AccountEndorsementSchema::create($connection);

		$this->repository = new PdoAccountEndorsementRepository($connection);
	}

	protected function repository(): AccountEndorsementRepository
	{
		return $this->repository;
	}
}
