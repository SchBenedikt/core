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
 * `GET /api/v1/remote-posts/{id}/likes|boosts|quotes?limit=&before=&before_id=`
 *
 * The engagement collections of one stored remote post; `{id}` is the remote
 * object id, a URL clients percent-encode as one path segment. The object
 * must be readable by the viewer — unknown or hidden objects answer 404 like
 * the detail route.
 *
 * Only engagement this instance observed is listed: local accounts' outbound
 * reactions and remote actors' stored activities. Peer-reported totals are
 * never fetched or fabricated.
 */
final class RemotePostEngagementHandler implements Handler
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
				'likes' => $this->engagement->likesForRemotePost($id, $request->userId, $limit, $before, $beforeId),
				'boosts' => $this->engagement->boostsForRemotePost($id, $request->userId, $limit, $before, $beforeId),
				default => $this->engagement->quotesForRemotePost($id, $request->userId, $limit, $before, $beforeId),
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
			'remote-posts.likes' => 'likes',
			'remote-posts.boosts' => 'boosts',
			'remote-posts.quotes' => 'quotes',
			default => throw HttpException::notFound('Unknown route.'),
		};
	}

	private function cursorParam(Request $request, string $name): ?string
	{
		$value = $request->queryParam($name);

		return is_string($value) && trim($value) !== '' ? trim($value) : null;
	}
}
