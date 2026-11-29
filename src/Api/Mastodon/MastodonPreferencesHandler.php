<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonPreferences;

/**
 * `GET {mastodon.prefix}/preferences`
 *
 * The signed-in account's posting defaults and reading controls in the
 * Mastodon preference shape. Fields the instance cannot honour stay absent;
 * the reading controls report the policy actually in force.
 */
final class MastodonPreferencesHandler implements Handler
{
	public function __construct(
		private readonly MastodonPreferences $preferences,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		return Response::json(
			$this->preferences->view($userId),
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
