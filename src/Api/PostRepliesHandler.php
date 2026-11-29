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
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\TimelineService;

use function is_string;

/**
 * `GET /api/v1/posts/{id}/replies?limit=&before=&before_id=`
 *
 * The direct replies to one post in the reader's thread order — the stored
 * `thread_sort` feed preference, `oldest` first when the reader never chose
 * — paged by a stable cursor. `newest` keeps the `before`/`before_id`
 * keyset; the other orders continue through `before_id` as an offset.
 * The parent must be visible to the reader (a hidden or restricted parent
 * answers 404 like the detail route) and every member passes the same
 * visibility and filter rules, so the collection never confirms what the
 * reader could not open.
 */
final class PostRepliesHandler implements Handler
{
	private readonly ?PostFilterPresenter $presenter;

	public function __construct(
		private readonly PostService $posts,
		private readonly ?MediaService $media = null,
		?FilterService $filters = null,
		private readonly ?AiContentService $aiContent = null,
		private readonly ?FeedPreferenceService $feedPreferences = null,
		private readonly ?ReactionService $reactions = null,
	) {
		$this->presenter = $filters === null ? null : new PostFilterPresenter($filters, $media, $aiContent);
	}

	public function handle(Request $request): Response
	{
		$id = (string) $request->attribute('id', '');
		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$before = $this->cursorParam($request, 'before');
		$beforeId = $this->cursorParam($request, 'before_id');
		$userId = $request->userId;

		// The stored thread order applies to every reader; a reader with no
		// account or no wired preference store gets the same default a
		// signed-in reader who never chose sees.
		$sort = $userId !== null && $this->feedPreferences !== null
			? $this->feedPreferences->preference($userId)->threadSort
			: FeedPreference::DEFAULT_THREAD_SORT;

		try {
			$page = $this->posts->replies(
				$id,
				$limit,
				$userId,
				$before,
				$beforeId,
				$sort,
				$this->reactions === null
					? null
					: static fn (array $postIds): array => $this->reactions->favouritesCountsForPosts($postIds),
			);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		return Response::json([
			'replies' => $this->present($page['replies'], $request),
			'has_more' => $page['has_more'],
			'next_before' => $page['next_before'],
			'next_before_id' => $page['next_before_id'],
		]);
	}

	private function cursorParam(Request $request, string $name): ?string
	{
		$value = $request->queryParam($name);

		return is_string($value) && trim($value) !== '' ? trim($value) : null;
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array<string, mixed>
	 */
	private function decorate(array $row, string $content): array
	{
		$row['ai_generated'] = $this->aiContent?->isAiGenerated($content) ?? false;

		return $row;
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
			if ($this->media === null) {
				return array_map(
					fn (Post $post): array => $this->decorate($post->toArray(), $post->content),
					$replies,
				);
			}

			return $this->media->presentPosts($replies, $userId);
		}

		return $this->presenter->present(
			$userId,
			FilterContext::Thread,
			$replies,
			FilterRequestParser::includeFiltered($request),
		);
	}
}
