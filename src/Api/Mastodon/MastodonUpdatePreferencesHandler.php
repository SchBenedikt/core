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
use AlohaSocial\Core\Service\Mastodon\MastodonRequestException;
use AlohaSocial\Core\Service\ValidationException;

use function array_is_list;

/**
 * `PUT {mastodon.prefix}/preferences`
 *
 * Writes the signed-in account's posting defaults and reading controls from
 * a Mastodon-shaped body. Keys this instance does not implement are ignored;
 * a present key with an invalid value answers 422.
 */
final class MastodonUpdatePreferencesHandler implements Handler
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

		$body = $request->payload();
		// An empty object decodes to the same empty array a `[]` body does;
		// both carry no changes, while a non-empty list is a malformed body.
		if ($body !== [] && array_is_list($body)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Expected a JSON object.',
			);
		}

		try {
			$view = $this->preferences->update($userId, $body);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		} catch (MastodonRequestException $exception) {
			throw new HttpException($exception->status, $exception->errorCode, $exception->getMessage());
		}

		return Response::json(
			$view,
			200,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
