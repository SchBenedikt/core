<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\PostEngagementService;
use AlohaSocial\Core\Service\TimelineService;

use function is_string;

/**
 * `GET /api/v1/posts/{id}/likes|boosts|quotes?limit=&before=&before_id=`
 *
 * One handler serves the three per-post engagement collections of a local
 * post; the bound route name selects the collection. The post must be
 * visible to the reader — a hidden or restricted post answers 404 like the
 * detail route — and every member is checked again inside the service, so
 * the collection never confirms what the reader could not open.
 *
 * Likes and boosts answer a member list; quotes answer a post list. Remote
 * peer-reported totals are not stored and are never fabricated.
 */
final class PostEngagementHandler implements Handler
{
	public function __construct(
		private readonly PostEngagementService $engagement,
	) {
	}

	public function handle(Request $request): Response
	{
		$collection = $this->collection($request);
		$id = (string) $request->attribute('id', '');
		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$before = $this->cursorParam($request, 'before');
		$beforeId = $this->cursorParam($request, 'before_id');

		try {
			$page = match ($collection) {
				'likes' => $this->engagement->likesForPost($id, $request->userId, $limit, $before, $beforeId),
				'boosts' => $this->engagement->boostsForPost($id, $request->userId, $limit, $before, $beforeId),
				default => $this->engagement->quotesForPost($id, $request->userId, $limit, $before, $beforeId),
			};
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		return Response::json($page);
	}

	private function collection(Request $request): string
	{
		// The bound route name selects the collection; an unbound or
		// unknown name is a 404 instead of silently serving quotes.
		return match ($request->routeName()) {
			'posts.likes' => 'likes',
			'posts.boosts' => 'boosts',
			'posts.quotes' => 'quotes',
			default => throw HttpException::notFound('Unknown route.'),
		};
	}

	private function cursorParam(Request $request, string $name): ?string
	{
		$value = $request->queryParam($name);

		return is_string($value) && trim($value) !== '' ? trim($value) : null;
	}
}
