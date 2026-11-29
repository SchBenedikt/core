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
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * Per-account feed read anchors under `/api/v1/markers/{feed}`.
 *
 * The anchor records which post the reader last saw in a named feed so a
 * host can render an unread boundary. Anchors are private, move forward
 * only, and reset clears them.
 */
final class FeedMarkerApiTest extends TestCase
{
	private Application $app;

	protected function setUp(): void
	{
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testMarkerLifecycleIsPrivateAndMonotonic(): void
	{
		$empty = $this->get('home', 'alice');
		self::assertSame(200, $empty->status);
		self::assertNull($empty->decodedBody()['marker']);

		$put = $this->put('home', 'alice', [
			'anchor_post_id' => 'post-1',
			'anchor_at' => '2026-11-11T09:00:00Z',
		]);
		self::assertSame(200, $put->status);
		self::assertSame('post-1', $put->decodedBody()['marker']['anchor_post_id']);
		self::assertSame('2026-11-11T10:00:00Z', $put->decodedBody()['marker']['updated_at']);

		// A newer anchor replaces it; an older one does not rewind it.
		$newer = $this->put('home', 'alice', [
			'anchor_post_id' => 'post-9',
			'anchor_at' => '2026-11-11T09:30:00Z',
		]);
		self::assertSame('post-9', $newer->decodedBody()['marker']['anchor_post_id']);

		$older = $this->put('home', 'alice', [
			'anchor_post_id' => 'post-0',
			'anchor_at' => '2026-11-11T08:00:00Z',
		]);
		self::assertSame('post-9', $older->decodedBody()['marker']['anchor_post_id']);

		$shown = $this->get('home', 'alice');
		self::assertSame('post-9', $shown->decodedBody()['marker']['anchor_post_id']);

		// Other accounts and other feeds never see the marker.
		self::assertNull($this->get('home', 'bob')->decodedBody()['marker']);
		self::assertNull($this->get('public', 'alice')->decodedBody()['marker']);

		$reset = $this->put('home', 'alice', ['reset' => true]);
		self::assertSame(200, $reset->status);
		self::assertNull($reset->decodedBody()['marker']);
		self::assertNull($this->get('home', 'alice')->decodedBody()['marker']);
	}

	public function testMarkersRequireAuthAndValidFeedNames(): void
	{
		$anonymous = $this->app->handle(new Request('GET', '/api/v1/markers/home'));
		self::assertSame(401, $anonymous->status);

		$anonymousPut = $this->app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/markers/home',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['anchor_post_id' => 'p', 'anchor_at' => '2026-11-11T09:00:00Z'], JSON_THROW_ON_ERROR),
		));
		self::assertSame(401, $anonymousPut->status);

		$invalid = $this->get('not a feed!', 'alice');
		self::assertSame(422, $invalid->status);

		$invalidPut = $this->put('not a feed!', 'alice', [
			'anchor_post_id' => 'p',
			'anchor_at' => '2026-11-11T09:00:00Z',
		]);
		self::assertSame(422, $invalidPut->status);

		$badBody = $this->put('home', 'alice', ['anchor_post_id' => 'p']);
		self::assertSame(422, $badBody->status);
	}

	private function get(string $feed, string $userId)
	{
		return $this->app->handle(new Request(
			method: 'GET',
			path: '/api/v1/markers/' . rawurlencode($feed),
			userId: $userId,
		));
	}

	private function put(string $feed, string $userId, array $body)
	{
		return $this->app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/markers/' . rawurlencode($feed),
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}
}
