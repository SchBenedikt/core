<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateSource;
use DateTimeImmutable;

use function array_slice;
use function count;
use function max;

/**
 * Wraps a fixed candidate list and records how the service used it, so the
 * evaluation test can assert the retrieval budget instead of trusting it.
 */
final class CountingCandidateSource implements RecommendationCandidateSource
{
	public int $calls = 0;

	public int $requestedLimit = 0;

	public int $returned = 0;

	/**
	 * @param list<RecommendationCandidate> $candidates
	 */
	public function __construct(
		private readonly array $candidates,
	) {
	}

	public function candidates(string $viewerId, int $limit, DateTimeImmutable $now): array
	{
		++$this->calls;
		$this->requestedLimit = $limit;
		$result = array_slice($this->candidates, 0, max(1, $limit));
		$this->returned = count($result);

		return $result;
	}
}
