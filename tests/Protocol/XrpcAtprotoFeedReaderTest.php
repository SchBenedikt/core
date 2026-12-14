<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\Atproto\AtprotoFeedException;
use AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoFeedReader;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class XrpcAtprotoFeedReaderTest extends TestCase
{
	private const FEED_URI = 'at://did:plc:alice.test/app.bsky.feed.generator/whats-hot';

	public function testAGeneratorIsResolvedWithItsUriAndCid(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], json_encode([
			'uri' => self::FEED_URI,
			'cid' => 'bafy-generator',
			'did' => 'did:plc:alice.test',
			'creator' => ['did' => 'did:plc:alice.test', 'handle' => 'alice.test'],
			'displayName' => 'What\'s Hot',
			'description' => 'Trending posts',
			'avatar' => 'https://cdn.example/avatar.png',
			'createdAt' => '2026-11-01T00:00:00.000Z',
			'likeCount' => 12,
		], JSON_THROW_ON_ERROR)));

		$generator = (new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getFeedGenerator($this->account(), self::FEED_URI);

		self::assertSame(self::FEED_URI, $generator->uri);
		self::assertSame('bafy-generator', $generator->cid);
		self::assertSame('did:plc:alice.test', $generator->did);
		self::assertSame('alice.test', $generator->creatorHandle);
		self::assertSame('What\'s Hot', $generator->displayName);
		self::assertSame(12, $generator->likeCount);
		self::assertSame(
			'https://pds.example/xrpc/app.bsky.feed.getFeedGenerator?feed=' . rawurlencode(self::FEED_URI),
			$http->requests[0]['url'],
		);
		self::assertSame('Bearer token', $http->requests[0]['headers']['Authorization']);
	}

	public function testAFeedPageKeepsTheCursorAndParsesLabels(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], json_encode([
			'cursor' => 'next-page',
			'feed' => [[
				'post' => [
					'uri' => 'at://did:plc:bob/app.bsky.feed.post/abc',
					'cid' => 'bafy-post',
					'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.test'],
					'text' => 'from the generator',
					'createdAt' => '2026-11-11T09:00:00.000Z',
					'labels' => [
						['val' => 'spam', 'src' => 'did:plc:labeler'],
						['val' => 'no-labeler'],
					],
				],
				'feedContext' => ['uri' => self::FEED_URI],
			]],
		], JSON_THROW_ON_ERROR)));

		$page = (new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getFeed($this->account(), self::FEED_URI, 25, 'incoming cursor');

		self::assertSame('next-page', $page->cursor);
		self::assertCount(1, $page->items);
		self::assertCount(1, $page->items[0]->labels);
		self::assertSame('spam', $page->items[0]->labels[0]->value);
		self::assertSame('did:plc:labeler', $page->items[0]->labels[0]->labelerDid);
		self::assertSame(
			'https://pds.example/xrpc/app.bsky.feed.getFeed?feed=' . rawurlencode(self::FEED_URI)
				. '&limit=25&cursor=incoming%20cursor',
			$http->requests[0]['url'],
		);
	}

	public function testTheFeedLimitIsClampedToTheProtocolMaximum(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], '{"feed":[]}'));

		(new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getFeed($this->account(), self::FEED_URI, 5000);

		self::assertStringContainsString('limit=100', $http->requests[0]['url']);
	}

	public function testSuggestedFeedsKeepOnlyGeneratorViews(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], json_encode([
			'feeds' => [
				['feed' => [
					'uri' => self::FEED_URI,
					'cid' => 'bafy-generator',
					'did' => 'did:plc:alice.test',
					'creator' => ['handle' => 'alice.test'],
				]],
				['feed' => ['uri' => 'at://did:plc:bob/app.bsky.graph.list/abc', 'cid' => 'bafy-list']],
			],
		], JSON_THROW_ON_ERROR)));

		$generators = (new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getSuggestedFeeds($this->account());

		self::assertCount(1, $generators);
		self::assertSame(self::FEED_URI, $generators[0]->uri);
		self::assertSame(
			'https://pds.example/xrpc/app.bsky.unspecced.getSuggestedFeeds?limit=50',
			$http->requests[0]['url'],
		);
	}

	public function testAnUnknownGeneratorIsDistinguishedFromAnOutage(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(404, [], '{}'));

		try {
			(new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getFeedGenerator($this->account(), self::FEED_URI);
			self::fail('Expected an AtprotoFeedException.');
		} catch (AtprotoFeedException $exception) {
			self::assertSame(AtprotoFeedException::GENERATOR_UNAVAILABLE, $exception->reason);
		}
	}

	public function testARefusedRequestIsNotAnEmptyFeed(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(502, [], '{}'));

		try {
			(new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getFeed($this->account(), self::FEED_URI);
			self::fail('Expected an AtprotoFeedException.');
		} catch (AtprotoFeedException $exception) {
			self::assertSame(AtprotoFeedException::UNAVAILABLE, $exception->reason);
		}
	}

	public function testAnUnreadableAnswerIsAnInvalidResponse(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], 'not json'));

		try {
			(new XrpcAtprotoFeedReader($http, null, new FederationTargetGuard()))->getFeed($this->account(), self::FEED_URI);
			self::fail('Expected an AtprotoFeedException.');
		} catch (AtprotoFeedException $exception) {
			self::assertSame(AtprotoFeedException::INVALID_RESPONSE, $exception->reason);
		}
	}

	private function account(): AtprotoAccount
	{
		return new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token');
	}
}
