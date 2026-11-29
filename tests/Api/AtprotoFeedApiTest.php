<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * The neutral AT Protocol feed routes end to end: subscribe resolves the
 * generator on the AppView, subscriptions persist per linked identity,
 * timeline pages pass the cursor through and provider failures map to
 * stable errors instead of an empty feed.
 */
final class AtprotoFeedApiTest extends TestCase
{
	private const FEED_URI = 'at://did:plc:alice.test/app.bsky.feed.generator/hot';

	private FrozenClock $clock;

	private FakeHttpClient $http;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->http = new FakeHttpClient();
	}

	public function testSubscribeListUnsubscribeRoundTrip(): void
	{
		$app = $this->app();
		$this->http->queueResponse($this->generatorResponse());

		$created = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/feeds',
			body: json_encode(['feed' => self::FEED_URI, 'pinned' => true], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $created->status);
		$body = json_decode($created->body, true, 64, JSON_THROW_ON_ERROR);
		self::assertSame(self::FEED_URI, $body['feed']['uri']);
		self::assertSame('bafy-generator', $body['feed']['cid']);
		self::assertSame('did:plc:alice', $body['feed']['account_did']);
		self::assertTrue($body['feed']['pinned']);

		$listed = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds',
			userId: 'alice',
		));
		$feeds = json_decode($listed->body, true, 64, JSON_THROW_ON_ERROR)['feeds'];
		self::assertCount(1, $feeds);
		self::assertSame(self::FEED_URI, $feeds[0]['uri']);

		$deleted = $app->handle(new Request(
			method: 'DELETE',
			path: '/api/v1/atproto/feeds',
			query: ['uri' => self::FEED_URI],
			userId: 'alice',
		));
		self::assertSame(200, $deleted->status);

		$after = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds',
			userId: 'alice',
		));
		self::assertSame([], json_decode($after->body, true, 64, JSON_THROW_ON_ERROR)['feeds']);
	}

	public function testTheTimelineRoutePagesWithACursor(): void
	{
		$app = $this->app();
		$this->http->queueResponse(new HttpResponse(200, [], json_encode([
			'cursor' => 'next-page',
			'feed' => [[
				'post' => [
					'uri' => 'at://did:plc:bob/app.bsky.feed.post/abc',
					'cid' => 'bafy-post',
					'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test', 'displayName' => 'Bob'],
					'text' => 'hello',
					'createdAt' => '2026-11-11T09:00:00.000Z',
				],
			]],
		], JSON_THROW_ON_ERROR)));

		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds/timeline',
			query: ['feed' => self::FEED_URI, 'limit' => '10', 'cursor' => 'page-1'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$body = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
		self::assertSame('next-page', $body['cursor']);
		self::assertCount(1, $body['feed']);
		self::assertSame('did:plc:bob', $body['feed'][0]['author']['did']);
		self::assertSame('hello', $body['feed'][0]['text']);

		self::assertSame(
			'https://pds.example/xrpc/app.bsky.feed.getFeed?feed=' . rawurlencode(self::FEED_URI)
				. '&limit=10&cursor=page-1',
			$this->http->requests[0]['url'],
		);
	}

	public function testTheTimelineSerializesTheResolvedLabelVerdict(): void
	{
		$app = $this->app();

		$subscribed = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/labelers',
			body: json_encode(['labeler_did' => 'did:plc:labeler'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $subscribed->status);

		$preference = $app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/atproto/label-preferences',
			body: json_encode(['label' => 'spam', 'action' => 'warn'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(200, $preference->status);

		$this->http->queueResponse(new HttpResponse(200, [], json_encode([
			'feed' => [[
				'post' => [
					'uri' => 'at://did:plc:bob/app.bsky.feed.post/abc',
					'cid' => 'bafy-post',
					'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test'],
					'text' => 'hello',
					'createdAt' => '2026-11-11T09:00:00.000Z',
					'labels' => [['val' => 'spam', 'src' => 'did:plc:labeler']],
				],
			]],
		], JSON_THROW_ON_ERROR)));

		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds/timeline',
			query: ['feed' => self::FEED_URI],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$item = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR)['feed'][0];
		self::assertSame([['value' => 'spam', 'src' => 'did:plc:labeler']], $item['labels']);
		self::assertSame('warn', $item['label_verdict']['action']);
		self::assertSame('spam', $item['label_verdict']['labels'][0]['value']);
		self::assertSame('did:plc:labeler', $item['label_verdict']['labels'][0]['src']);
	}

	public function testTheGeneratorResolveAndSuggestedRoutes(): void
	{
		$app = $this->app();
		$this->http->queueResponse($this->generatorResponse());
		$this->http->queueResponse(new HttpResponse(200, [], json_encode([
			'feeds' => [['feed' => [
				'uri' => self::FEED_URI,
				'cid' => 'bafy-generator',
				'did' => 'did:plc:alice.test',
				'creator' => ['handle' => 'alice.test'],
			]]],
		], JSON_THROW_ON_ERROR)));

		$resolved = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feed-generators',
			query: ['uri' => self::FEED_URI],
			userId: 'alice',
		));
		self::assertSame(200, $resolved->status);
		self::assertSame(self::FEED_URI, json_decode($resolved->body, true, 64, JSON_THROW_ON_ERROR)['feed']['uri']);

		$suggested = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds/suggested',
			userId: 'alice',
		));
		self::assertCount(1, json_decode($suggested->body, true, 64, JSON_THROW_ON_ERROR)['feeds']);
	}

	public function testAnUnknownGeneratorAnswers422AndAnOutage502(): void
	{
		$app = $this->app();
		$this->http->queueResponse(new HttpResponse(404, [], '{}'));

		$missing = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/feeds',
			body: json_encode(['feed' => self::FEED_URI], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(422, $missing->status);
		self::assertSame(
			'atproto_feed_generator_unavailable',
			json_decode($missing->body, true, 64, JSON_THROW_ON_ERROR)['error']['code'],
		);

		$this->http->queueResponse(new HttpResponse(502, [], '{}'));
		$outage = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds/timeline',
			query: ['feed' => self::FEED_URI],
			userId: 'alice',
		));
		self::assertSame(502, $outage->status);
		self::assertSame(
			'atproto_feed_unavailable',
			json_decode($outage->body, true, 64, JSON_THROW_ON_ERROR)['error']['code'],
		);
	}

	public function testAnInvalidFeedUriIsAValidationError(): void
	{
		$app = $this->app();

		$response = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/feeds',
			body: json_encode(['feed' => 'at://did:plc:alice/app.bsky.feed.post/abc'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(422, $response->status);
		self::assertArrayHasKey('feed', json_decode($response->body, true, 64, JSON_THROW_ON_ERROR)['error']['fields']);
	}

	public function testAnonymousAndUnlinkedCallersAreRefused(): void
	{
		$app = $this->app();

		$anonymous = $app->handle(new Request(method: 'GET', path: '/api/v1/atproto/feeds'));
		self::assertSame(401, $anonymous->status);

		$unlinked = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/feeds',
			userId: 'mallory',
		));
		self::assertSame(409, $unlinked->status);
		self::assertSame(
			'atproto_account_not_connected',
			json_decode($unlinked->body, true, 64, JSON_THROW_ON_ERROR)['error']['code'],
		);
	}

	private function app(): Application
	{
		return Application::inMemory(
			clock: $this->clock,
			httpClient: $this->http,
			atprotoAccounts: new InMemoryAtprotoAccountResolver([
				'alice' => new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token'),
			]),
		);
	}

	private function generatorResponse(): HttpResponse
	{
		return new HttpResponse(200, [], json_encode([
			'uri' => self::FEED_URI,
			'cid' => 'bafy-generator',
			'did' => 'did:plc:alice.test',
			'creator' => ['did' => 'did:plc:alice.test', 'handle' => 'alice.test'],
			'displayName' => 'What\'s Hot',
			'description' => 'Trending',
			'avatar' => 'https://cdn.example/a.png',
			'createdAt' => '2026-11-01T00:00:00.000Z',
			'likeCount' => 5,
		], JSON_THROW_ON_ERROR));
	}
}
