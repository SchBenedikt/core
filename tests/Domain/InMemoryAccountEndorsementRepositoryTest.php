<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\AccountEndorsementRepository;
use AlohaSocial\Core\Domain\Account\InMemoryAccountEndorsementRepository;

final class InMemoryAccountEndorsementRepositoryTest extends AccountEndorsementRepositoryTestCase
{
	private AccountEndorsementRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryAccountEndorsementRepository();
	}

	protected function repository(): AccountEndorsementRepository
	{
		return $this->repository;
	}
}
