<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoRecommendationRepositoryTest extends RecommendationRepositoryTestCase
{
	private PdoRecommendationRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		RecommendationSchema::create($connection);
		$this->repository = new PdoRecommendationRepository($connection);
	}

	protected function repository(): RecommendationRepository
	{
		return $this->repository;
	}
}
