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
use AlohaSocial\Core\Service\PhotoTagService;

use function is_string;
use function trim;

/**
 * `POST /api/v1/compose/tag/untagme`
 *
 * Takes the viewer's own name off a post's photo. Being named in somebody's
 * picture is not something to need their permission to leave, so this route
 * consults only the tag row — never the post's audience — and answers
 * `{"untagged": false}` when there was no such name, including when the post
 * does not exist at all.
 */
final class ComposeUntagMeHandler implements Handler
{
	public function __construct(
		private readonly PhotoTagService $tags,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$body = $request->json();

		$statusId = $body['status_id'] ?? null;
		if (!is_string($statusId) || trim($statusId) === '') {
			throw HttpException::validationFailed(['status_id' => 'status_id must be a non-empty string.']);
		}

		return Response::json([
			'untagged' => $this->tags->untagme(trim($statusId), $userId),
		]);
	}
}
