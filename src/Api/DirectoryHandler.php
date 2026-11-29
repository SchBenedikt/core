<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\DiscoveryService;

/**
 * `GET /api/v1/directory?limit=&offset=`
 *
 * The public profile directory: local accounts that opted in to discovery,
 * in the host's order. `total` counts every discoverable account, not just
 * the page. The route is public, like the reference directory; the account
 * entries carry no viewer relationship.
 */
final class DirectoryHandler implements Handler
{
	public function __construct(
		private readonly DiscoveryService $discovery,
	) {
	}

	public function handle(Request $request): Response
	{
		$page = $this->discovery->directory(
			$request->queryInt('limit', DiscoveryService::DEFAULT_LIMIT, 1, DiscoveryService::MAX_LIMIT),
			$request->queryInt('offset', 0, 0, 1_000_000),
		);

		return Response::json($page, 200, ['Cache-Control' => 'public, max-age=60']);
	}
}
