<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Domain\Account\InMemoryFeaturedTagRepository;

final class InMemoryFeaturedTagRepositoryTest extends FeaturedTagRepositoryTestCase
{
	private FeaturedTagRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryFeaturedTagRepository();
	}

	protected function repository(): FeaturedTagRepository
	{
		return $this->repository;
	}
}
