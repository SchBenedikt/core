<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;

final class InMemoryHiddenDomainRepositoryTest extends HiddenDomainRepositoryTestCase
{
	private HiddenDomainRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryHiddenDomainRepository();
	}

	protected function repository(): HiddenDomainRepository
	{
		return $this->repository;
	}
}
