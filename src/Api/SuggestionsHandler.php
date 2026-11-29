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
use AlohaSocial\Core\Service\DiscoveryService;

/**
 * `GET /api/v1/suggestions?limit=`
 *
 * Accounts the signed-in reader may want to follow: the host's discoverable
 * pool minus the reader, their follows, blocks, mutes and dismissed
 * suggestions. Each entry carries the neutral account shape plus the
 * host-provided `reason`, which may be null.
 */
final class SuggestionsHandler implements Handler
{
	public function __construct(
		private readonly DiscoveryService $discovery,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		return Response::json([
			'suggestions' => $this->discovery->suggestions(
				$userId,
				$request->queryInt('limit', DiscoveryService::DEFAULT_LIMIT, 1, DiscoveryService::MAX_LIMIT),
			),
		], 200, ['Cache-Control' => 'private, no-store']);
	}
}
