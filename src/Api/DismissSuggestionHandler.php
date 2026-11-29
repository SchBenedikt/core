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
use AlohaSocial\Core\Service\ValidationException;

/**
 * `DELETE /api/v1/suggestions/{id}`
 *
 * "Stop suggesting this account": persists the dismissal for the signed-in
 * reader. Idempotent — dismissing an account that was never suggested still
 * answers success, matching the reference behaviour.
 */
final class DismissSuggestionHandler implements Handler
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

		try {
			$this->discovery->dismiss($userId, $request->attribute('id', ''));
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::json(['dismissed' => true], 200, ['Cache-Control' => 'private, no-store']);
	}
}
