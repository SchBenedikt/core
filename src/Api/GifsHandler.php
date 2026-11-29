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
use AlohaSocial\Core\Service\GifService;

/**
 * `GET /api/v1/gifs`
 *
 * The curated GIF library for the composer picker: `q` filters slug and
 * title, `limit` defaults to 24 and caps at 200, `offset` pages. The route
 * requires a signed-in viewer — the picker only exists inside the composer,
 * so there is no reason to hand the whole library to anonymous callers.
 */
final class GifsHandler implements Handler
{
	public function __construct(
		private readonly ?GifService $gifs,
	) {
	}

	public function handle(Request $request): Response
	{
		if ($this->gifs === null) {
			throw new HttpException(503, 'gif_not_configured', 'GIF storage is not configured.');
		}

		$query = $request->queryParam('q');
		$query = $query === null ? null : trim($query);

		return Response::json($this->gifs->search(
			$query,
			$request->queryInt('limit', GifService::DEFAULT_LIMIT, 1, GifService::MAX_LIMIT),
			$request->queryInt('offset', 0, 0, 1_000_000),
		));
	}
}
