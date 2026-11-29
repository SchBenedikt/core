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

/**
 * `PUT /api/v1/preferences`
 *
 * Writes the signed-in account's posting defaults and reading controls.
 * An empty `expand_media` puts the account back to following the instance
 * default; every other value is one of the three known media policies.
 */
final class UpdatePreferencesHandler implements Handler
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
		if (array_is_list($input)) {
			throw HttpException::validationFailed(['body' => 'Expected a JSON object.']);
		}

		try {
			$this->preferences->update($userId, $input);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::json(
			['preference' => $this->preferences->view($userId)],
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
