<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\FederatedTrendingService;
use AlohaSocial\Core\Service\Search\SearchService;
use InvalidArgumentException;

use function in_array;
use function is_string;
use function strtolower;
use function trim;

/**
 * `GET /api/v1/trends/federated?kind=&limit=&offset=&window=&lang=&q=`
 *
 * Federated trends over the public posts this instance stores locally and
 * received from peers. `kind` is `hashtags` (default), `links` or `accounts`;
 * `window` is in seconds and bounded like `/trends`, `offset` pages the
 * deterministic ranking and `lang`/`q` narrow the corpus and the keys. The
 * route is public: an optional token only adds the reader's own block, mute
 * and domain-hide exclusions.
 */
final class FederatedTrendingHandler implements Handler
{
	public function __construct(
		private readonly FederatedTrendingService $trending,
	) {
	}

	public function handle(Request $request): Response
	{
		$kind = $request->queryParam('kind', 'hashtags');
		$kind = is_string($kind) ? strtolower(trim($kind)) : '';
		if (!in_array($kind, FederatedTrendingService::KINDS, true)) {
			throw HttpException::validationFailed([
				'kind' => 'kind must be one of hashtags, links or accounts.',
			]);
		}

		$language = $request->queryParam('lang');
		$query = $request->queryParam('q');

		try {
			return Response::json($this->trending->trends(
				$request->userId,
				$kind,
				$request->queryInt('limit', FederatedTrendingService::DEFAULT_LIMIT, 1, FederatedTrendingService::MAX_LIMIT),
				$request->queryInt('offset', 0, 0, FederatedTrendingService::MAX_OFFSET),
				$request->queryInt(
					'window',
					SearchService::DEFAULT_TREND_WINDOW_SECONDS,
					60,
					SearchService::MAX_TREND_WINDOW_SECONDS,
				),
				is_string($language) && trim($language) !== '' ? $language : null,
				is_string($query) ? $query : null,
			));
		} catch (InvalidArgumentException $exception) {
			throw HttpException::validationFailed(['filter' => $exception->getMessage()]);
		}
	}
}
