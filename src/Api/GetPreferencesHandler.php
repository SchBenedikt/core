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
 * `GET /api/v1/preferences`
 *
 * The signed-in account's posting defaults and reading controls: stored
 * choices next to the media policy actually in force.
 */
final class GetPreferencesHandler implements Handler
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
			['preference' => $this->preferences->view($userId)],
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
