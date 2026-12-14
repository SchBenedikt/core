<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Protocol\ActivityPub\OrderedCollection;
use AlohaSocial\Core\Service\Federation\PostEngagementCollectionService;
use AlohaSocial\Core\Service\InvalidCursorException;

use function is_string;
use function trim;

/**
 * `GET /@{handle}/{token}/replies|likes|shares`
 *
 * One handler serves the three per-post engagement collections of a local
 * post under the author's actor path, the shape the reference exposes as
 * `/@{username}/{token}/…`. The bare path answers the `OrderedCollection`
 * root; `?limit=` alone answers the first `OrderedCollectionPage` and the
 * `before`/`before_id` pair continues it — the same cursor semantics as the
 * REST collections. The answer is always ActivityStreams JSON: these are
 * protocol endpoints, not content-negotiated reads.
 */
final class PostEngagementCollectionsHandler implements Handler
{
	public function __construct(
		private readonly PostEngagementCollectionService $collections,
	) {
	}

	public function handle(Request $request): Response
	{
		$kind = $this->kind($request);
		$limit = $request->queryInt(
			'limit',
			OrderedCollection::DEFAULT_LIMIT,
			1,
			OrderedCollection::MAX_LIMIT,
		);
		$before = $this->cursorParam($request, 'before');
		$beforeId = $this->cursorParam($request, 'before_id');

		// A page is requested by any cursor or paging parameter; the bare
		// path stays the collection root.
		$page = $request->queryParam('before') !== null
			|| $request->queryParam('before_id') !== null
			|| $request->queryParam('limit') !== null;

		try {
			$document = $this->collections->collection(
				(string) $request->attribute('handle', ''),
				(string) $request->attribute('token', ''),
				$kind,
				$request->userId,
				$page,
				$limit,
				$before,
				$beforeId,
			);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		} catch (ConfigurationException) {
			throw new HttpException(
				503,
				'instance_not_configured',
				'The instance URL is not configured.',
			);
		}

		return Response::json($document, 200, ['Content-Type' => ActorHandler::CONTENT_TYPE]);
	}

	private function kind(Request $request): string
	{
		// The bound route name selects the kind; an unbound or unknown
		// name is a 404 instead of silently serving replies.
		return match ($request->routeName()) {
			'actors.post.replies' => 'replies',
			'actors.post.likes' => 'likes',
			'actors.post.shares' => 'shares',
			default => throw HttpException::notFound('Unknown route.'),
		};
	}

	private function cursorParam(Request $request, string $name): ?string
	{
		$value = $request->queryParam($name);

		return is_string($value) && trim($value) !== '' ? trim($value) : null;
	}
}
