<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\TimelineService;

/**
 * `GET /api/v1/posts/{id}/replies?limit=`
 *
 * The direct replies to one post, newest first. The parent must be visible
 * to the reader (a hidden or restricted parent answers 404 like the detail
 * route) and every member passes the same visibility and filter rules, so
 * the collection never confirms what the reader could not open.
 */
final class PostRepliesHandler implements Handler
{
	private readonly ?PostFilterPresenter $presenter;

	public function __construct(
		private readonly PostService $posts,
		private readonly ?MediaService $media = null,
		?FilterService $filters = null,
	) {
		$this->presenter = $filters === null ? null : new PostFilterPresenter($filters, $media);
	}

	public function handle(Request $request): Response
	{
		$id = (string) $request->attribute('id', '');
		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);

		try {
			$replies = $this->posts->replies($id, $limit, $request->userId);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		}

		$presented = $this->present($replies, $request);

		return Response::json(['replies' => $presented]);
	}

	/**
	 * @param list<Post> $replies
	 *
	 * @return list<array<string, mixed>>
	 */
	private function present(array $replies, Request $request): array
	{
		$userId = $request->userId;
		if ($this->presenter === null || $userId === null) {
			return $this->media === null
				? array_map(static fn (Post $post): array => $post->toArray(), $replies)
				: $this->media->presentPosts($replies);
		}

		return $this->presenter->present(
			$userId,
			FilterContext::Thread,
			$replies,
			FilterRequestParser::includeFiltered($request),
		);
	}
}
