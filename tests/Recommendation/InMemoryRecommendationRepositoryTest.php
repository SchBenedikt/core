<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;

final class InMemoryRecommendationRepositoryTest extends RecommendationRepositoryTestCase
{
	private InMemoryRecommendationRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryRecommendationRepository();
	}

	protected function repository(): RecommendationRepository
	{
		return $this->repository;
	}
}
