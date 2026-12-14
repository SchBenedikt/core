<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use JsonException;

use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function min;
use function rawurlencode;
use function rtrim;

/**
 * Searches posts and actors through the AppView XRPC endpoints.
 *
 * The account's PDS is the default AppView (it proxies the read), so the
 * same bearer/DPoP transport as the timeline reader applies. A failed
 * request is an exception rather than an empty page: an empty page would
 * tell the host "no results" when the truth is "we could not ask".
 */
final class XrpcAtprotoSearchReader implements AtprotoSearchReader
{
	public const POSTS_ENDPOINT = '/xrpc/app.bsky.feed.searchPosts';

	public const ACTORS_ENDPOINT = '/xrpc/app.bsky.actor.searchActors';

	public const MAX_LIMIT = 100;

	private readonly AtprotoPdsRequest $requests;

	public function __construct(
		HttpClient $http,
		?DpopResourceProofProvider $dpop = null,
		?FederationTargetGuard $targetGuard = null,
	) {
		$this->requests = new AtprotoPdsRequest($http, $dpop, $targetGuard);
	}

	public function searchPosts(
		AtprotoAccount $account,
		string $query,
		int $limit = AtprotoSearchReader::DEFAULT_LIMIT,
		?string $cursor = null,
		string $sort = AtprotoSearchReader::SORT_TOP,
	): AtprotoTimelinePage {
		if (!in_array($sort, [AtprotoSearchReader::SORT_TOP, AtprotoSearchReader::SORT_LATEST], true)) {
			throw new AtprotoSearchException(
				AtprotoSearchException::INVALID_RESPONSE,
				'Unsupported AT Protocol post search sort.',
			);
		}

		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$url = rtrim($account->pdsUrl, '/') . self::POSTS_ENDPOINT
			. '?q=' . rawurlencode($query)
			. '&limit=' . $limit
			. '&sort=' . rawurlencode($sort);
		if ($cursor !== null && $cursor !== '') {
			$url .= '&cursor=' . rawurlencode($cursor);
		}

		$response = $this->get($account, $url);
		$decoded = $this->decode($response);

		$posts = is_array($decoded) ? ($decoded['posts'] ?? null) : null;
		if (!is_array($posts)) {
			throw new AtprotoSearchException(
				AtprotoSearchException::INVALID_RESPONSE,
				'The AppView returned no post search page.',
			);
		}

		$items = [];
		foreach ($posts as $post) {
			if (!is_array($post)) {
				continue;
			}

			$item = AtprotoTimelineItem::fromView($post);
			if ($item !== null) {
				$items[] = $item;
			}
		}

		return new AtprotoTimelinePage($items, self::cursor($decoded));
	}

	public function searchActors(
		AtprotoAccount $account,
		string $query,
		int $limit = AtprotoSearchReader::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoActorSearchPage {
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$url = rtrim($account->pdsUrl, '/') . self::ACTORS_ENDPOINT
			. '?q=' . rawurlencode($query)
			. '&limit=' . $limit;
		if ($cursor !== null && $cursor !== '') {
			$url .= '&cursor=' . rawurlencode($cursor);
		}

		$response = $this->get($account, $url);
		$decoded = $this->decode($response);

		$actors = is_array($decoded) ? ($decoded['actors'] ?? null) : null;
		if (!is_array($actors)) {
			throw new AtprotoSearchException(
				AtprotoSearchException::INVALID_RESPONSE,
				'The AppView returned no actor search page.',
			);
		}

		$results = [];
		foreach ($actors as $actor) {
			if (!is_array($actor)) {
				continue;
			}

			$result = AtprotoActorSearchResult::fromView($actor);
			if ($result !== null) {
				$results[] = $result;
			}
		}

		return new AtprotoActorSearchPage($results, self::cursor($decoded));
	}

	/**
	 * @throws AtprotoSearchException
	 */
	private function get(AtprotoAccount $account, string $url): HttpResponse
	{
		try {
			$response = $this->requests->send('GET', $url, $account, '', [
				'Accept' => 'application/json',
			]);
		} catch (HttpClientException) {
			throw new AtprotoSearchException(
				AtprotoSearchException::UNAVAILABLE,
				'The AppView could not be reached.',
			);
		}

		if (!$response->isSuccessful()) {
			throw new AtprotoSearchException(
				AtprotoSearchException::UNAVAILABLE,
				'The AppView refused the search request.',
			);
		}

		return $response;
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws AtprotoSearchException
	 */
	private function decode(HttpResponse $response): array
	{
		try {
			$decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new AtprotoSearchException(
				AtprotoSearchException::INVALID_RESPONSE,
				'The AppView returned an unreadable response.',
			);
		}

		if (!is_array($decoded)) {
			throw new AtprotoSearchException(
				AtprotoSearchException::INVALID_RESPONSE,
				'The AppView returned an unreadable response.',
			);
		}

		return $decoded;
	}

	/**
	 * @param array<string, mixed> $decoded
	 */
	private static function cursor(array $decoded): ?string
	{
		$cursor = $decoded['cursor'] ?? null;

		return is_string($cursor) && $cursor !== '' ? $cursor : null;
	}
}
