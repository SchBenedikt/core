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
use AlohaSocial\Core\Service\FeedPreferenceService;

/**
 * `GET /api/v1/feed/preferences`
 */
final class GetFeedPreferencesHandler implements Handler
{
	public function __construct(
		private readonly FeedPreferenceService $preferences,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		return Response::json(
			['preference' => $this->preferences->preference($userId)->toArray()],
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
