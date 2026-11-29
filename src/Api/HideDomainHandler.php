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
use AlohaSocial\Core\Service\DomainHideService;
use AlohaSocial\Core\Service\ValidationException;

/**
 * `POST /api/v1/domain_hides`
 *
 * Hides a whole domain for the signed-in account. Repeating the call updates
 * the stored row, so the endpoint is idempotent.
 */
final class HideDomainHandler implements Handler
{
	public function __construct(
		private readonly DomainHideService $domainHides,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$payload = $request->payload();
		$input = is_array($payload) ? ($payload['domain'] ?? null) : null;

		try {
			[$hidden, $created] = $this->domainHides->hide($userId, $input);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::json($hidden->toArray(), $created ? 201 : 200, ['Cache-Control' => 'private, no-store']);
	}
}
