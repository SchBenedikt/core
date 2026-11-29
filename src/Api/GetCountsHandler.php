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
 * `GET /api/v1/social/counts`
 *
 * Whether the signed-in account hides like, boost, reply and follower
 * numbers. Hidden is the default for every account.
 */
final class GetCountsHandler implements Handler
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
			['hide' => $this->preferences->preference($userId)->hideCounts],
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
