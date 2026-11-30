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
 * The neutral AT Protocol search route end to end: post and actor queries
 * reach the AppView as the linked identity, cursors pass through, provider
 * failures map to stable errors and labelled results carry the viewer's
 * resolved verdict.
 */
final class AtprotoSearchApiTest extends TestCase
{
	private FrozenClock $clock;

	private FakeHttpClient $http;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->http = new FakeHttpClient();
	}

	public function testPostSearchPagesWithACursor(): void
	{
		$app = $this->app();
		$this->http->queueResponse(new HttpResponse(200, [], json_encode([
			'cursor' => 'next-page',
			'posts' => [[
				'uri' => 'at://did:plc:bob/app.bsky.feed.post/abc',
				'cid' => 'bafy-post',
				'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test', 'displayName' => 'Bob'],
				'text' => 'hello',
				'createdAt' => '2026-11-11T09:00:00.000Z',
			]],
		], JSON_THROW_ON_ERROR)));

		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hello world', 'limit' => '10', 'cursor' => 'page-1', 'sort' => 'latest'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$body = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
		self::assertSame('next-page', $body['cursor']);
		self::assertCount(1, $body['posts']);
		self::assertSame('did:plc:bob', $body['posts'][0]['author']['did']);
		self::assertSame('hello', $body['posts'][0]['text']);

		self::assertSame(
			'https://pds.example/xrpc/app.bsky.feed.searchPosts?q=hello%20world&limit=10&sort=latest&cursor=page-1',
			$this->http->requests[0]['url'],
		);
	}

	public function testActorSearchReturnsProfiles(): void
	{
		$app = $this->app();
		$this->http->queueResponse(new HttpResponse(200, [], json_encode([
			'cursor' => 'actors-next',
			'actors' => [[
				'did' => 'did:plc:bob',
				'handle' => 'bob.test',
				'displayName' => 'Bob',
				'description' => 'a bob',
				'avatar' => 'https://cdn.example/bob.png',
				'followersCount' => 12,
				'followsCount' => 3,
				'postsCount' => 40,
			]],
		], JSON_THROW_ON_ERROR)));

		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'bob', 'type' => 'actors'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$body = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
		self::assertSame('actors-next', $body['cursor']);
		self::assertCount(1, $body['actors']);
		self::assertSame('did:plc:bob', $body['actors'][0]['did']);
		self::assertSame('bob.test', $body['actors'][0]['handle']);
		self::assertSame(12, $body['actors'][0]['followers_count']);
		self::assertSame(40, $body['actors'][0]['posts_count']);

		self::assertSame(
			'https://pds.example/xrpc/app.bsky.actor.searchActors?q=bob&limit=30',
			$this->http->requests[0]['url'],
		);
	}

	public function testPostSearchSerializesTheResolvedLabelVerdict(): void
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
			'posts' => [[
				'uri' => 'at://did:plc:bob/app.bsky.feed.post/abc',
				'cid' => 'bafy-post',
				'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test'],
				'text' => 'hello',
				'createdAt' => '2026-11-11T09:00:00.000Z',
				'labels' => [['val' => 'spam', 'src' => 'did:plc:labeler']],
			]],
		], JSON_THROW_ON_ERROR)));

		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hello'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$item = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR)['posts'][0];
		self::assertSame([['value' => 'spam', 'src' => 'did:plc:labeler']], $item['labels']);
		self::assertSame('warn', $item['label_verdict']['action']);
		self::assertSame('spam', $item['label_verdict']['labels'][0]['value']);
	}

	public function testLabelsFromUnsubscribedLabelersAreIgnored(): void
	{
		$app = $this->app();
		$this->http->queueResponse(new HttpResponse(200, [], json_encode([
			'posts' => [
				[
					'uri' => 'at://did:plc:bob/app.bsky.feed.post/abc',
					'cid' => 'bafy-post',
					'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test'],
					'text' => 'labelled',
					'labels' => [['val' => 'spam', 'src' => 'did:plc:labeler']],
				],
				[
					'uri' => 'at://did:plc:bob/app.bsky.feed.post/def',
					'cid' => 'bafy-post-2',
					'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test'],
					'text' => 'plain',
				],
			],
			'actors' => [],
		], JSON_THROW_ON_ERROR)));

		// The viewer subscribes to no labeler, so the label cannot be judged
		// and is ignored rather than served: both posts come back and the
		// labelled one carries no verdict.
		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hello'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$posts = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR)['posts'];
		self::assertCount(2, $posts);
		self::assertNull($posts[0]['label_verdict']);
		self::assertNull($posts[1]['label_verdict']);
	}

	public function testInvalidQueriesAreValidationErrors(): void
	{
		$app = $this->app();

		$missing = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			userId: 'alice',
		));
		self::assertSame(422, $missing->status);
		self::assertArrayHasKey('q', json_decode($missing->body, true, 64, JSON_THROW_ON_ERROR)['error']['fields']);

		$badType = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hi', 'type' => 'tags'],
			userId: 'alice',
		));
		self::assertSame(422, $badType->status);

		$badSort = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hi', 'sort' => 'hot'],
			userId: 'alice',
		));
		self::assertSame(422, $badSort->status);
	}

	public function testAnAppViewOutageAnswers502(): void
	{
		$app = $this->app();
		$this->http->queueResponse(new HttpResponse(503, [], '{}'));

		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hi'],
			userId: 'alice',
		));

		self::assertSame(502, $response->status);
		self::assertSame(
			'atproto_search_unavailable',
			json_decode($response->body, true, 64, JSON_THROW_ON_ERROR)['error']['code'],
		);
	}

	public function testAnonymousAndUnlinkedCallersAreRefused(): void
	{
		$app = $this->app();

		$anonymous = $app->handle(new Request(method: 'GET', path: '/api/v1/atproto/search', query: ['q' => 'hi']));
		self::assertSame(401, $anonymous->status);

		$unlinked = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/search',
			query: ['q' => 'hi'],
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
}
