<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/v1/timelines/link` and `GET /api/v1/trends/links` against the
 * real kernel.
 *
 * The link timeline is exact and public: a post cannot enter it through a
 * different URL spelling, a restricted visibility or a tombstone. Trending
 * links count distinct public posts in the window.
 */
final class LinkFeedsApiTest extends TestCase
{
	private const URL = 'https://example.com/story';

	private Application $app;

	private MutableClock $clock;

	protected function setUp(): void
	{
		$this->clock = new MutableClock();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testLinkTimelineIsExactPublicAndCursorAware(): void
	{
		$old = $this->post('Read ' . self::URL);
		$unlisted = $this->post('unlisted ' . self::URL, 'unlisted', 'bob');
		$this->post('followers ' . self::URL, 'followers', 'bob');
		$this->post('direct ' . self::URL, 'direct', recipientIds: ['bob']);
		$this->post('other https://example.com/other');
		$deleted = $this->post('gone ' . self::URL);
		$this->app->handle(new Request('DELETE', '/api/v1/posts/' . $deleted, userId: 'alice'));

		$response = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/link',
			['url' => self::URL],
		));

		self::assertSame(200, $response->status);
		self::assertSame(self::URL, $response->decodedBody()['url']);
		// Unlisted is readable by link but never listed by a URL.
		self::assertSame(
			[$old],
			array_column($response->decodedBody()['posts'], 'id'),
		);
		self::assertSame(200, $this->app->handle(new Request('GET', '/api/v1/posts/' . $unlisted))->status);

		$limited = $this->app->handle(new Request('GET', '/api/v1/timelines/link', [
			'url' => self::URL,
			'limit' => '1',
		]));
		self::assertSame([$old], array_column($limited->decodedBody()['posts'], 'id'));
	}

	public function testLinkTimelineNormalizesTheUrlParameter(): void
	{
		$this->post('HTTPS://EXAMPLE.COM:443/story?utm=1#top');

		$normalized = $this->app->handle(new Request('GET', '/api/v1/timelines/link', [
			'url' => 'https://example.com/story?utm=1',
		]));
		self::assertSame(200, $normalized->status);
		self::assertSame([], $normalized->decodedBody()['posts']);

		$spelling = $this->app->handle(new Request('GET', '/api/v1/timelines/link', [
			'url' => 'HTTPS://EXAMPLE.COM:443/story?utm=1#top',
		]));
		self::assertSame(200, $spelling->status);
		self::assertSame(1, count($spelling->decodedBody()['posts']));
		self::assertSame(
			'https://example.com/story?utm=1#top',
			$spelling->decodedBody()['url'],
		);
	}

	public function testMissingMalformedAndUnknownUrlsAreEmptyPages(): void
	{
		$this->post('Read ' . self::URL);

		foreach ([null, '', 'not a url', 'ftp://example.com/x'] as $url) {
			$query = $url === null ? [] : ['url' => $url];
			$response = $this->app->handle(new Request('GET', '/api/v1/timelines/link', $query));
			self::assertSame(200, $response->status);
			self::assertSame([], $response->decodedBody()['posts']);
		}

		$unknown = $this->app->handle(new Request('GET', '/api/v1/timelines/link', [
			'url' => 'https://example.com/never-posted',
		]));
		self::assertSame(200, $unknown->status);
		self::assertSame([], $unknown->decodedBody()['posts']);

		$invalidCursor = $this->app->handle(new Request('GET', '/api/v1/timelines/link', [
			'url' => self::URL,
			'before' => 'soon',
		]));
		self::assertSame(400, $invalidCursor->status);
		self::assertSame('invalid_cursor', $invalidCursor->decodedBody()['error']['code']);
	}

	public function testTrendingLinksRankDistinctPublicPostsInTheWindow(): void
	{
		$hot = 'https://example.com/hot';
		$cold = 'https://example.com/cold';
		$this->post('hot ' . $hot . ' and cold ' . $cold);
		$this->post('hot again ' . $hot);
		$this->post('hot unlisted ' . $hot, 'unlisted', 'bob');

		$response = $this->app->handle(new Request('GET', '/api/v1/trends/links'));

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertSame(604800, $body['window_seconds']);
		self::assertSame(
			[
				['url' => $hot, 'shares' => 2],
				['url' => $cold, 'shares' => 1],
			],
			$body['links'],
		);

		$limited = $this->app->handle(new Request('GET', '/api/v1/trends/links', ['limit' => '1']));
		self::assertSame([['url' => $hot, 'shares' => 2]], $limited->decodedBody()['links']);

		$offset = $this->app->handle(new Request('GET', '/api/v1/trends/links', ['offset' => '1']));
		self::assertSame([['url' => $cold, 'shares' => 1]], $offset->decodedBody()['links']);

		// A week later the default window no longer sees the posts; widening
		// it brings the same ranking back.
		$this->clock->advance(8 * 86400);
		$expired = $this->app->handle(new Request('GET', '/api/v1/trends/links'));
		self::assertSame([], $expired->decodedBody()['links']);

		$wide = $this->app->handle(new Request('GET', '/api/v1/trends/links', ['window' => '1209600']));
		self::assertSame(
			[
				['url' => $hot, 'shares' => 2],
				['url' => $cold, 'shares' => 1],
			],
			$wide->decodedBody()['links'],
		);
	}

	private function post(
		string $content,
		string $visibility = 'public',
		string $authorId = 'alice',
		array $recipientIds = [],
	): string {
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'visibility' => $visibility,
				'recipient_ids' => $recipientIds,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));

		self::assertSame(201, $response->status, $response->body);

		$this->clock->advance(60);

		return $response->decodedBody()['post']['id'];
	}
}
