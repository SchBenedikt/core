<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPendingEventRepository;

final class InMemoryAtprotoPendingEventRepositoryTest extends AtprotoPendingEventRepositoryTestCase
{
	private InMemoryAtprotoPendingEventRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryAtprotoPendingEventRepository();
	}

	protected function repository(): InMemoryAtprotoPendingEventRepository
	{
		return $this->repository;
	}
}
