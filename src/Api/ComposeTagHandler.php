<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Tagging\PhotoTag;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\PhotoTagService;
use AlohaSocial\Core\Service\ValidationException;

use function array_is_list;
use function array_map;
use function is_array;
use function is_string;
use function trim;

/**
 * `POST /api/v1/compose/tag`
 *
 * Replaces the named-people list of one of the viewer's own photo posts.
 * `accounts` is the whole list the post should end up naming, not what to
 * add: anybody dropped from it is untagged. Only the post's author may name
 * anybody in it; anybody else asking gets the same 404 an unknown post gets,
 * so the route is not an existence oracle. A post without a picture and a
 * list past {@see PhotoTagService::MAX_TAGS} are 422s.
 */
final class ComposeTagHandler implements Handler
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

		$accounts = $body['accounts'] ?? [];
		if (!is_array($accounts) || !array_is_list($accounts)) {
			throw HttpException::validationFailed(['accounts' => 'accounts must be a list of handles or ids.']);
		}
		foreach ($accounts as $account) {
			if (!is_string($account)) {
				throw HttpException::validationFailed(['accounts' => 'accounts must be a list of strings.']);
			}
		}

		try {
			$tags = $this->tags->setTags(trim($statusId), $userId, $accounts);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}

		return Response::json([
			'tagged_people' => array_map(
				static fn (PhotoTag $tag): array => $tag->toArray(),
				$tags,
			),
		]);
	}
}
