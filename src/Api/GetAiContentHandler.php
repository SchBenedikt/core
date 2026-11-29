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
use AlohaSocial\Core\Service\UserPreferenceService;

/**
 * `GET /api/v1/social/ai-content`
 *
 * Whether the signed-in account hides posts that carry an AI label.
 */
final class GetAiContentHandler implements Handler
{
	public function __construct(
		private readonly UserPreferenceService $preferences,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		return Response::json(
			['hide' => $this->preferences->preference($userId)->hideAi],
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
