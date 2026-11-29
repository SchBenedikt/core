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
use AlohaSocial\Core\Service\ValidationException;

use function array_is_list;

/**
 * `PATCH /api/v1/feed/preferences`
 *
 * Display preferences only: the stored values steer timeline filtering and
 * never widen what the reader may see.
 */
final class UpdateFeedPreferencesHandler implements Handler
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

		$input = $request->payload();
		if (array_is_list($input)) {
			throw HttpException::validationFailed(['body' => 'Expected a JSON object.']);
		}

		try {
			$preference = $this->preferences->update($userId, $input);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::json(['preference' => $preference->toArray()], 200, ['Cache-Control' => 'private, no-store']);
	}
}
