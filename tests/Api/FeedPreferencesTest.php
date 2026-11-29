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
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_column;
use function assert;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET|PATCH /api/v1/feed/preferences` through the real kernel.
 *
 * The stored values are display preferences: the home timeline applies them
 * only when the request does not carry its own `hide_replies`/`hide_boosts`
 * query parameter, and every entry still passes the same visibility rules.
 */
final class FeedPreferencesTest extends TestCase
{
	private Application $app;

	protected function setUp(): void
	{
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testPreferencesDefaultToTheHistoricalBehaviour(): void
	{
		$response = $this->get('alice');

		self::assertSame(200, $response->status);
		self::assertSame(
			['hide_replies' => true, 'hide_boosts' => false],
			[
				'hide_replies' => $response->decodedBody()['preference']['hide_replies'],
				'hide_boosts' => $response->decodedBody()['preference']['hide_boosts'],
			],
		);
	}

	public function testPreferencesRequireAuthentication(): void
	{
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/feed/preferences'))->status);
		self::assertSame(401, $this->app->handle(new Request(
			'PATCH',
			'/api/v1/feed/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: '{"hide_replies":false}',
		))->status);
	}

	public function testUpdatingPreferencesPersistsPerAccount(): void
	{
		$response = $this->patch('alice', ['hide_replies' => false, 'hide_boosts' => true]);

		self::assertSame(200, $response->status);
		$stored = $response->decodedBody()['preference'];
		self::assertFalse($stored['hide_replies']);
		self::assertTrue($stored['hide_boosts']);
		self::assertArrayHasKey('updated_at', $stored);

		$reread = $this->get('alice');
		self::assertFalse($reread->decodedBody()['preference']['hide_replies']);
		self::assertTrue($reread->decodedBody()['preference']['hide_boosts']);

		// Another reader keeps its own defaults.
		self::assertTrue($this->get('bob')->decodedBody()['preference']['hide_replies']);
	}

	public function testAValidationFailureChangesNothing(): void
	{
		$response = $this->patch('alice', ['hide_replies' => 'yes']);

		self::assertSame(422, $response->status);
		self::assertTrue($this->get('alice')->decodedBody()['preference']['hide_replies']);
	}

	public function testTheStoredPreferenceDrivesTheHomeTimelineUntilAQueryParamOverridesIt(): void
	{
		$this->follow('alice', 'bob');
		$root = $this->createPost('bob', 'root post');
		$rootId = $this->createPostId($root);
		$this->createPost('bob', 'a reply', $rootId);

		// Default: replies stay hidden.
		self::assertSame(['root post'], $this->homeContents('alice'));

		// Persisted opt-in shows the reply without any query parameter.
		$this->patch('alice', ['hide_replies' => false]);
		self::assertContains('a reply', $this->homeContents('alice'));

		// An explicit query parameter still wins over the stored preference.
		$overridden = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			query: ['hide_replies' => 'true'],
			userId: 'alice',
		));
		self::assertSame(['root post'], array_column($overridden->decodedBody()['posts'], 'content'));
	}

	public function testThreadSortDefaultsToOldestAndPersists(): void
	{
		$stored = $this->get('alice')->decodedBody()['preference'];
		self::assertSame('oldest', $stored['thread_sort']);

		$response = $this->patch('alice', ['thread_sort' => 'newest']);
		self::assertSame(200, $response->status);
		self::assertSame('newest', $response->decodedBody()['preference']['thread_sort']);
		self::assertSame('newest', $this->get('alice')->decodedBody()['preference']['thread_sort']);

		// The other display choices are untouched by a thread-sort update.
		self::assertTrue($this->get('alice')->decodedBody()['preference']['hide_replies']);
	}

	public function testAnUnknownThreadSortIsRejected(): void
	{
		$response = $this->patch('alice', ['thread_sort' => 'sideways']);

		self::assertSame(422, $response->status);
		self::assertSame('oldest', $this->get('alice')->decodedBody()['preference']['thread_sort']);
	}

	public function testTheStoredPreferenceDrivesPublicAndHashtagTimelines(): void
	{
		$root = $this->createPost('bob', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('bob', 'a reply #topic', $rootId);

		// Defaults keep replies out of both feeds for a signed-in reader.
		self::assertSame(['root #topic'], $this->timelineContents('alice', '/api/v1/timelines/public'));
		self::assertSame(['root #topic'], $this->timelineContents('alice', '/api/v1/timelines/tag/topic'));

		$this->patch('alice', ['hide_replies' => false]);

		self::assertContains('a reply #topic', $this->timelineContents('alice', '/api/v1/timelines/public'));
		self::assertContains('a reply #topic', $this->timelineContents('alice', '/api/v1/timelines/tag/topic'));

		// An explicit query parameter still wins over the stored preference.
		$overridden = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/public',
			query: ['hide_replies' => 'true'],
			userId: 'alice',
		));
		self::assertSame(['root #topic'], array_column($overridden->decodedBody()['posts'], 'content'));
	}

	/** @return list<string> */
	private function timelineContents(string $userId, string $path): array
	{
		$response = $this->app->handle(new Request('GET', $path, userId: $userId));
		self::assertSame(200, $response->status);

		return array_column($response->decodedBody()['posts'], 'content');
	}

	/** @return list<string> */
	private function homeContents(string $userId): array
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/timelines/home', userId: $userId));
		self::assertSame(200, $response->status);

		return array_column($response->decodedBody()['posts'], 'content');
	}

	private function get(string $userId): Response
	{
		return $this->app->handle(new Request('GET', '/api/v1/feed/preferences', userId: $userId));
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function patch(string $userId, array $body): Response
	{
		return $this->app->handle(new Request(
			'PATCH',
			'/api/v1/feed/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}

	private function follow(string $followerId, string $targetId): void
	{
		$response = $this->app->handle(new Request(
			'POST',
			'/api/v1/accounts/' . rawurlencode($targetId) . '/follow',
			userId: $followerId,
		));
		self::assertSame(200, $response->status);
	}

	private function createPost(string $authorId, string $content, ?string $inReplyToId = null): Response
	{
		return $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'in_reply_to_id' => $inReplyToId,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));
	}

	private function createPostId(Response $response): string
	{
		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		$body = $response->decodedBody();
		assert(is_array($body) && is_array($body['post']));

		return (string) $body['post']['id'];
	}
}
