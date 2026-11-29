<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Domain\Account\FeaturedTagSchema;
use AlohaSocial\Core\Domain\Account\PdoFeaturedTagRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoFeaturedTagRepositoryTest extends FeaturedTagRepositoryTestCase
{
	private FeaturedTagRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		FeaturedTagSchema::create($connection);

		$this->repository = new PdoFeaturedTagRepository($connection);
	}

	protected function repository(): FeaturedTagRepository
	{
		return $this->repository;
	}
}
