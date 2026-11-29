<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\AccountNoteRepository;
use AlohaSocial\Core\Domain\Account\AccountNoteSchema;
use AlohaSocial\Core\Domain\Account\PdoAccountNoteRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoAccountNoteRepositoryTest extends AccountNoteRepositoryTestCase
{
	private AccountNoteRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		AccountNoteSchema::create($connection);

		$this->repository = new PdoAccountNoteRepository($connection);
	}

	protected function repository(): AccountNoteRepository
	{
		return $this->repository;
	}
}
