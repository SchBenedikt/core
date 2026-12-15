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
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * Neutral favourite/bookmark writes share the Mastodon endpoints'
 * service: idempotent per account and post, favourites notify the
 * author, bookmarks stay private.
 */
final class PostFavouriteBookmarkTest extends TestCase
{
	private Application $app;

	protected function setUp(): void
	{
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testAFavouriteLandsIdempotentlyAndNotifiesTheAuthor(): void
	{
		$id = $this->postId();

		$response = $this->act('POST', '/api/v1/posts/' . $id . '/favourite', 'bob');
		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertTrue($response->decodedBody()['post']['favourited']);

		$retry = $this->act('POST', '/api/v1/posts/' . $id . '/favourite', 'bob');
		self::assertSame(200, $retry->status);
		self::assertTrue($retry->decodedBody()['post']['favourited']);

		$notifications = $this->act('GET', '/api/v1/notifications', 'alice')->decodedBody()['notifications'] ?? [];
		$favourites = array_filter($notifications, static fn (array $n): bool => ($n['type'] ?? null) === 'favourite');
		self::assertCount(1, $favourites);
	}

	public function testUnfavouritingRemovesAndIsANoOpWhenAbsent(): void
	{
		$id = $this->postId();
		$this->act('POST', '/api/v1/posts/' . $id . '/favourite', 'bob');

		$response = $this->act('DELETE', '/api/v1/posts/' . $id . '/favourite', 'bob');
		self::assertSame(200, $response->status);
		self::assertFalse($response->decodedBody()['post']['favourited']);

		$again = $this->act('DELETE', '/api/v1/posts/' . $id . '/favourite', 'bob');
		self::assertSame(200, $again->status);
		self::assertFalse($again->decodedBody()['post']['favourited']);
	}

	public function testABookmarkIsPrivateAndIdempotent(): void
	{
		$id = $this->postId();

		$response = $this->act('POST', '/api/v1/posts/' . $id . '/bookmark', 'bob');
		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertTrue($response->decodedBody()['post']['bookmarked']);

		$retry = $this->act('POST', '/api/v1/posts/' . $id . '/bookmark', 'bob');
		self::assertSame(200, $retry->status);
		self::assertTrue($retry->decodedBody()['post']['bookmarked']);

		$notifications = $this->act('GET', '/api/v1/notifications', 'alice')->decodedBody()['notifications'] ?? [];
		self::assertSame([], $notifications);

		$removed = $this->act('DELETE', '/api/v1/posts/' . $id . '/bookmark', 'bob');
		self::assertSame(200, $removed->status);
		self::assertFalse($removed->decodedBody()['post']['bookmarked']);
	}

	public function testOwnPostFavouriteDoesNotSelfNotify(): void
	{
		$id = $this->postId();

		$response = $this->act('POST', '/api/v1/posts/' . $id . '/favourite', 'alice');

		self::assertSame(200, $response->status);
		self::assertTrue($response->decodedBody()['post']['favourited']);
		$notifications = $this->act('GET', '/api/v1/notifications', 'alice')->decodedBody()['notifications'] ?? [];
		self::assertSame([], $notifications);
	}

	public function testUnknownPostsAnswerNotFound(): void
	{
		self::assertSame(404, $this->act('POST', '/api/v1/posts/nope/favourite', 'bob')->status);
		self::assertSame(404, $this->act('DELETE', '/api/v1/posts/nope/favourite', 'bob')->status);
		self::assertSame(404, $this->act('POST', '/api/v1/posts/nope/bookmark', 'bob')->status);
		self::assertSame(404, $this->act('DELETE', '/api/v1/posts/nope/bookmark', 'bob')->status);
	}

	private function postId(): string
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'hello'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));

		return $response->decodedBody()['post']['id'];
	}

	private function act(string $method, string $path, string $userId): Response
	{
		return $this->app->handle(new Request($method, $path, [], userId: $userId));
	}
}
