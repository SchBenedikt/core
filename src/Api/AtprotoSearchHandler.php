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
use AlohaSocial\Core\Protocol\Atproto\AtprotoActorSearchPage;
use AlohaSocial\Core\Protocol\Atproto\AtprotoActorSearchResult;
use AlohaSocial\Core\Protocol\Atproto\AtprotoSearchException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoSearchReader;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineItem;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelinePage;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\Atproto\AtprotoSearchService;

use function array_map;
use function in_array;
use function is_string;

/**
 * The neutral AT Protocol search route:
 *
 * - `GET /api/v1/atproto/search`  post or actor search (`q`, `type`, `limit`, `cursor`, `sort`, `account_did`)
 *
 * `type` selects `posts` (default) or `actors`; `sort` applies to post
 * search only (`top` default, `latest`). Every call acts as the signed-in
 * user's linked AT identity; `account_did` selects a specific linked
 * identity on a multi-identity account. Results pass the same host
 * moderation policy and viewer label verdicts as every other AT Protocol
 * read.
 */
final class AtprotoSearchHandler implements Handler
{
	private const SEARCH = '/api/v1/atproto/search';

	private const TYPE_POSTS = 'posts';

	private const TYPE_ACTORS = 'actors';

	public function __construct(
		private readonly ?AtprotoSearchService $search,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$service = $this->search;
		if ($service === null) {
			throw new HttpException(503, 'atproto_not_configured', 'AT Protocol search is not configured on this host.');
		}

		if (!($request->method === 'GET' && $request->path === self::SEARCH)) {
			throw HttpException::notFound('Unknown route.');
		}

		try {
			return $this->search($service, $userId, $request);
		} catch (AtprotoNotConfiguredException $exception) {
			throw new HttpException(503, 'atproto_not_configured', $exception->getMessage());
		} catch (AtprotoAccountNotConnectedException $exception) {
			throw new HttpException(409, 'atproto_account_not_connected', $exception->getMessage());
		} catch (AtprotoSearchException $exception) {
			throw new HttpException(502, 'atproto_search_unavailable', 'The AppView could not serve this search.');
		}
	}

	private function search(AtprotoSearchService $service, string $userId, Request $request): Response
	{
		$query = $request->queryParam('q');
		if (!is_string($query) || $query === '') {
			throw HttpException::validationFailed(['q' => 'q must be a non-empty search query.']);
		}

		$type = $request->queryParam('type', self::TYPE_POSTS);
		if (!is_string($type) || !in_array($type, [self::TYPE_POSTS, self::TYPE_ACTORS], true)) {
			throw HttpException::validationFailed(['type' => 'type must be "posts" or "actors".']);
		}

		$sort = $request->queryParam('sort', AtprotoSearchReader::SORT_TOP);
		if (!is_string($sort)
			|| !in_array($sort, [AtprotoSearchReader::SORT_TOP, AtprotoSearchReader::SORT_LATEST], true)
		) {
			throw HttpException::validationFailed(['sort' => 'sort must be "top" or "latest".']);
		}

		$limit = $request->queryInt('limit', AtprotoSearchReader::DEFAULT_LIMIT, 1, 100);
		$cursor = $request->queryParam('cursor');
		$accountDid = $request->queryParam('account_did');
		$cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
		$accountDid = is_string($accountDid) && $accountDid !== '' ? $accountDid : null;

		if ($type === self::TYPE_ACTORS) {
			$page = $service->actors($userId, $query, $limit, $cursor, $accountDid);

			return Response::json(self::actorPage($page));
		}

		$page = $service->posts($userId, $query, $limit, $cursor, $sort, $accountDid);

		return Response::json(self::postPage($page));
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function postPage(AtprotoTimelinePage $page): array
	{
		return [
			'posts' => array_map(self::post(...), $page->items),
			'cursor' => $page->cursor,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function actorPage(AtprotoActorSearchPage $page): array
	{
		return [
			'actors' => array_map(self::actor(...), $page->actors),
			'cursor' => $page->cursor,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function post(AtprotoTimelineItem $item): array
	{
		return [
			'uri' => $item->uri,
			'cid' => $item->cid,
			'author' => [
				'did' => $item->authorDid,
				'handle' => $item->authorHandle,
				'display_name' => $item->authorDisplayName,
			],
			'text' => $item->text,
			'created_at' => $item->createdAt,
			'indexed_at' => $item->indexedAt,
			'reply_count' => $item->replyCount,
			'repost_count' => $item->repostCount,
			'like_count' => $item->likeCount,
			'embed' => $item->embed,
			'labels' => array_map(
				static fn ($label): array => ['value' => $label->value, 'src' => $label->labelerDid],
				$item->labels,
			),
			// The viewer's resolved label decision so clients can tell a
			// warned item from an unjudged one; `null` when no label applied.
			'label_verdict' => $item->labelVerdict?->toArray(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function actor(AtprotoActorSearchResult $actor): array
	{
		return [
			'did' => $actor->did,
			'handle' => $actor->handle,
			'display_name' => $actor->displayName,
			'description' => $actor->description,
			'avatar' => $actor->avatar,
			'indexed_at' => $actor->indexedAt,
			'followers_count' => $actor->followersCount,
			'follows_count' => $actor->followsCount,
			'posts_count' => $actor->postsCount,
			'labels' => array_map(
				static fn ($label): array => ['value' => $label->value, 'src' => $label->labelerDid],
				$actor->labels,
			),
			'label_verdict' => $actor->labelVerdict?->toArray(),
		];
	}
}
