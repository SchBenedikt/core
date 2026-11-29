<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\AccountNoteRepository;
use AlohaSocial\Core\Domain\Account\InMemoryAccountNoteRepository;

final class InMemoryAccountNoteRepositoryTest extends AccountNoteRepositoryTestCase
{
	private AccountNoteRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryAccountNoteRepository();
	}

	protected function repository(): AccountNoteRepository
	{
		return $this->repository;
	}
}
