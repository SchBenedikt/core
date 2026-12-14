<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedGenerator;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use JsonException;

use function is_array;
use function is_string;
use function json_decode;
use function max;
use function min;
use function rawurlencode;
use function rtrim;

/**
 * Reads custom feeds through the AppView XRPC endpoints.
 *
 * The account's PDS is the default AppView (it proxies the read), so the
 * same bearer/DPoP transport as the timeline reader applies. A failed
 * request is an exception rather than an empty page: an empty page would
 * tell the host "no posts" when the truth is "we could not ask".
 */
final class XrpcAtprotoFeedReader implements AtprotoFeedReader
{
	public const GENERATOR_ENDPOINT = '/xrpc/app.bsky.feed.getFeedGenerator';

	public const FEED_ENDPOINT = '/xrpc/app.bsky.feed.getFeed';

	public const SUGGESTED_ENDPOINT = '/xrpc/app.bsky.unspecced.getSuggestedFeeds';

	public const MAX_LIMIT = 100;

	private readonly AtprotoPdsRequest $requests;

	public function __construct(
		HttpClient $http,
		?DpopResourceProofProvider $dpop = null,
		?FederationTargetGuard $targetGuard = null,
	) {
		$this->requests = new AtprotoPdsRequest($http, $dpop, $targetGuard);
	}

	public function getFeedGenerator(
		AtprotoAccount $account,
		string $feedUri,
	): AtprotoFeedGenerator {
		$url = rtrim($account->pdsUrl, '/') . self::GENERATOR_ENDPOINT . '?feed=' . rawurlencode($feedUri);

		$response = $this->get($account, $url);
		$decoded = $this->decode($response);

		$generator = AtprotoFeedGenerator::fromView($decoded);
		if ($generator === null) {
			throw new AtprotoFeedException(
				AtprotoFeedException::INVALID_RESPONSE,
				'The AppView returned no readable feed generator.',
			);
		}

		return $generator;
	}

	public function getFeed(
		AtprotoAccount $account,
		string $feedUri,
		int $limit = AtprotoTimelineReader::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoTimelinePage {
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$url = rtrim($account->pdsUrl, '/') . self::FEED_ENDPOINT
			. '?feed=' . rawurlencode($feedUri) . '&limit=' . $limit;
		if ($cursor !== null && $cursor !== '') {
			$url .= '&cursor=' . rawurlencode($cursor);
		}

		$response = $this->get($account, $url);
		$decoded = $this->decode($response);

		$feed = is_array($decoded) ? ($decoded['feed'] ?? null) : null;
		if (!is_array($feed)) {
			throw new AtprotoFeedException(
				AtprotoFeedException::INVALID_RESPONSE,
				'The AppView returned no feed page.',
			);
		}

		$items = [];
		foreach ($feed as $entry) {
			$post = is_array($entry) ? ($entry['post'] ?? null) : null;
			if (!is_array($post)) {
				continue;
			}

			$item = AtprotoTimelineItem::fromView($post);
			if ($item !== null) {
				$items[] = $item;
			}
		}

		$cursor = $decoded['cursor'] ?? null;

		return new AtprotoTimelinePage($items, is_string($cursor) && $cursor !== '' ? $cursor : null);
	}

	public function getSuggestedFeeds(
		AtprotoAccount $account,
		int $limit = AtprotoFeedReader::SUGGESTED_LIMIT,
	): array {
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$url = rtrim($account->pdsUrl, '/') . self::SUGGESTED_ENDPOINT . '?limit=' . $limit;

		$response = $this->get($account, $url);
		$decoded = $this->decode($response);

		$feeds = is_array($decoded) ? ($decoded['feeds'] ?? null) : null;
		if (!is_array($feeds)) {
			throw new AtprotoFeedException(
				AtprotoFeedException::INVALID_RESPONSE,
				'The AppView returned no suggested feeds.',
			);
		}

		$result = [];
		foreach ($feeds as $entry) {
			$view = is_array($entry) ? ($entry['feed'] ?? null) : null;
			if (!is_array($view)) {
				continue;
			}

			$generator = AtprotoFeedGenerator::fromView($view);
			if ($generator !== null) {
				$result[] = $generator;
			}
		}

		return $result;
	}

	/**
	 * @throws AtprotoFeedException
	 */
	private function get(AtprotoAccount $account, string $url): HttpResponse
	{
		try {
			$response = $this->requests->send('GET', $url, $account, '', [
				'Accept' => 'application/json',
			]);
		} catch (HttpClientException) {
			throw new AtprotoFeedException(
				AtprotoFeedException::UNAVAILABLE,
				'The AppView could not be reached.',
			);
		}

		if (!$response->isSuccessful()) {
			throw new AtprotoFeedException(
				$response->status === 404
					? AtprotoFeedException::GENERATOR_UNAVAILABLE
					: AtprotoFeedException::UNAVAILABLE,
				'The AppView refused the feed request.',
			);
		}

		return $response;
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws AtprotoFeedException
	 */
	private function decode(HttpResponse $response): array
	{
		try {
			$decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new AtprotoFeedException(
				AtprotoFeedException::INVALID_RESPONSE,
				'The AppView returned an unreadable response.',
			);
		}

		if (!is_array($decoded)) {
			throw new AtprotoFeedException(
				AtprotoFeedException::INVALID_RESPONSE,
				'The AppView returned an unreadable response.',
			);
		}

		return $decoded;
	}
}
