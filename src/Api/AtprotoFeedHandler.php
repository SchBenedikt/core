<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Atproto\AtprotoFeedGenerator;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscription;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Protocol\Atproto\AtprotoFeedException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineItem;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineReader;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoFeedService;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\ValidationException;

use function array_map;
use function is_bool;
use function is_string;

/**
 * The neutral AT Protocol feed routes:
 *
 * - `GET    /api/v1/atproto/feeds`              saved subscriptions
 * - `POST   /api/v1/atproto/feeds`              subscribe to a generator
 * - `DELETE /api/v1/atproto/feeds`              unsubscribe (`uri`, optional `account_did`)
 * - `GET    /api/v1/atproto/feeds/suggested`    AppView suggestions
 * - `GET    /api/v1/atproto/feeds/timeline`     one bounded feed page
 * - `GET    /api/v1/atproto/feed-generators`    resolve a generator (`uri`)
 *
 * Every route acts as the signed-in user's linked AT identity; `account_did`
 * selects a specific linked identity on a multi-identity account.
 */
final class AtprotoFeedHandler implements Handler
{
	private const FEEDS = '/api/v1/atproto/feeds';

	private const SUGGESTED = '/api/v1/atproto/feeds/suggested';

	private const TIMELINE = '/api/v1/atproto/feeds/timeline';

	private const GENERATORS = '/api/v1/atproto/feed-generators';

	public function __construct(
		private readonly ?AtprotoFeedService $feeds,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$service = $this->feeds;
		if ($service === null) {
			throw new HttpException(503, 'atproto_not_configured', 'AT Protocol feeds are not configured on this host.');
		}

		try {
			return match (true) {
				$request->method === 'GET' && $request->path === self::FEEDS => $this->list($service, $userId, $request),
				$request->method === 'POST' && $request->path === self::FEEDS => $this->subscribe($service, $userId, $request),
				$request->method === 'DELETE' && $request->path === self::FEEDS => $this->unsubscribe($service, $userId, $request),
				$request->method === 'GET' && $request->path === self::SUGGESTED => $this->suggested($service, $userId, $request),
				$request->method === 'GET' && $request->path === self::TIMELINE => $this->timeline($service, $userId, $request),
				$request->method === 'GET' && $request->path === self::GENERATORS => $this->generator($service, $userId, $request),
				default => throw HttpException::notFound('Unknown route.'),
			};
		} catch (AtprotoNotConfiguredException $exception) {
			throw new HttpException(503, 'atproto_not_configured', $exception->getMessage());
		} catch (AtprotoAccountNotConnectedException $exception) {
			throw new HttpException(409, 'atproto_account_not_connected', $exception->getMessage());
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		} catch (AtprotoFeedException $exception) {
			throw $this->feedError($exception);
		}
	}

	private function list(AtprotoFeedService $service, string $userId, Request $request): Response
	{
		$subscriptions = $service->subscriptions($userId, $this->accountDid($request));

		return Response::json(['feeds' => array_map(
			static fn (AtprotoFeedSubscription $subscription): array => $subscription->toArray(),
			$subscriptions,
		)]);
	}

	private function subscribe(AtprotoFeedService $service, string $userId, Request $request): Response
	{
		$body = $request->json();
		$feed = $body['feed'] ?? null;
		if (!is_string($feed) || $feed === '') {
			throw HttpException::validationFailed(['feed' => 'feed must be an at:// URI.']);
		}

		$pinned = $body['pinned'] ?? false;
		if (!is_bool($pinned)) {
			throw HttpException::validationFailed(['pinned' => 'pinned must be a boolean.']);
		}

		$accountDid = $this->bodyAccountDid($body) ?? $this->accountDid($request);

		$subscription = $service->subscribe($userId, $feed, $accountDid, $pinned);

		return Response::json(['feed' => $subscription->toArray()], 201);
	}

	private function unsubscribe(AtprotoFeedService $service, string $userId, Request $request): Response
	{
		$body = $request->json();
		$uri = $body['uri'] ?? $request->queryParam('uri');
		if (!is_string($uri) || $uri === '') {
			throw HttpException::validationFailed(['uri' => 'uri must be an at:// URI.']);
		}

		$service->unsubscribe($userId, $uri, $this->bodyAccountDid($body) ?? $this->accountDid($request));

		return Response::json((object) []);
	}

	private function suggested(AtprotoFeedService $service, string $userId, Request $request): Response
	{
		$generators = $service->suggested($userId, $this->accountDid($request));

		return Response::json(['feeds' => array_map(
			static fn (AtprotoFeedGenerator $generator): array => $generator->toArray(),
			$generators,
		)]);
	}

	private function timeline(AtprotoFeedService $service, string $userId, Request $request): Response
	{
		$feed = $request->queryParam('feed');
		if (!is_string($feed) || $feed === '') {
			throw HttpException::validationFailed(['feed' => 'feed must be an at:// URI.']);
		}

		$limit = $request->queryInt('limit', AtprotoTimelineReader::DEFAULT_LIMIT, 1, 100);
		$cursor = $request->queryParam('cursor');

		$page = $service->feed(
			$userId,
			$feed,
			$limit,
			is_string($cursor) && $cursor !== '' ? $cursor : null,
			$this->accountDid($request),
		);

		return Response::json([
			'feed' => array_map(self::item(...), $page->items),
			'cursor' => $page->cursor,
		]);
	}

	private function generator(AtprotoFeedService $service, string $userId, Request $request): Response
	{
		$uri = $request->queryParam('uri');
		if (!is_string($uri) || $uri === '') {
			throw HttpException::validationFailed(['uri' => 'uri must be an at:// URI.']);
		}

		return Response::json([
			'feed' => $service->generator($userId, $uri, $this->accountDid($request))->toArray(),
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function item(AtprotoTimelineItem $item): array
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

	private function feedError(AtprotoFeedException $exception): HttpException
	{
		return match ($exception->reason) {
			AtprotoFeedException::GENERATOR_UNAVAILABLE => new HttpException(
				422,
				'atproto_feed_generator_unavailable',
				'The AppView does not know this feed generator.',
			),
			default => new HttpException(502, 'atproto_feed_unavailable', 'The AppView could not serve this feed.'),
		};
	}

	private function accountDid(Request $request): ?string
	{
		$did = $request->queryParam('account_did');

		return is_string($did) && $did !== '' ? $did : null;
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function bodyAccountDid(array $body): ?string
	{
		$did = $body['account_did'] ?? null;

		return is_string($did) && $did !== '' ? $did : null;
	}
}
