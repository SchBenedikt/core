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
use AlohaSocial\Core\Service\Story\StoryDisabledException;
use AlohaSocial\Core\Service\Story\StoryNotFoundException;
use AlohaSocial\Core\Service\Story\StoryService;
use AlohaSocial\Core\Service\ValidationException;

use function trim;

/**
 * `DELETE /api/v1/stories/{id}/reactions/{emoji}`
 *
 * The emoji is percent-encoded in the path. Removing an absent reaction is a
 * successful no-op and changes nothing.
 */
final class UnreactFromStoryHandler implements Handler
{
	public function __construct(
		private readonly StoryService $stories,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$emoji = (string) $request->attribute('emoji', '');
		if (trim($emoji) === '') {
			throw HttpException::validationFailed(
				['emoji' => 'An emoji is required.'],
				'The reaction needs an emoji.',
			);
		}

		try {
			$this->stories->unreact($userId, (string) $request->attribute('id', ''), $emoji);
		} catch (StoryDisabledException $exception) {
			throw new HttpException(503, 'stories_disabled', $exception->getMessage());
		} catch (StoryNotFoundException $exception) {
			throw HttpException::notFound($exception->getMessage());
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::empty();
	}
}
