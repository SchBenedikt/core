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
use AlohaSocial\Core\Service\ValidationException;

use function array_is_list;
use function is_array;

/**
 * `PATCH /api/v1/social/ai-content`
 *
 * Turns the hide-AI-posts switch and answers with the new state. A `hide`
 * that is missing or unclear is a 422 — a request that cannot say what it
 * wants must not flip a privacy switch.
 */
final class UpdateAiContentHandler implements Handler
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

		$input = $request->payload();
		if (!is_array($input) || array_is_list($input)) {
			throw HttpException::validationFailed(['body' => 'Expected a JSON object.']);
		}

		try {
			$preference = $this->preferences->setHidden($userId, $input['hide'] ?? null, false);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::json(['hide' => $preference->hideAi], 200, ['Cache-Control' => 'private, no-store']);
	}
}
