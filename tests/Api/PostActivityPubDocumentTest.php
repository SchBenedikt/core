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

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/posts/{id}` content negotiation through the real kernel.
 *
 * The post URL is also the object id every outbound activity carries, so a
 * peer fetching it with an ActivityStreams Accept header must get the same
 * Note Create and Update embed — under the same visibility rule as the
 * native read. Anything else keeps the native JSON shape.
 */
final class PostActivityPubDocumentTest extends TestCase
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

	public function testAnActivityStreamsAcceptGetsTheDereferenceableNote(): void
	{
		$post = $this->createPost('alice', 'hello federation');

		$response = $this->get($post['id'], 'application/activity+json');

		self::assertSame(200, $response->status);
		self::assertStringContainsString(
			'application/activity+json',
			(string) $response->header('content-type'),
		);

		$document = $response->decodedBody();
		self::assertSame('https://www.w3.org/ns/activitystreams', $document['@context']);
		self::assertSame('Note', $document['type']);
		self::assertSame('https://social.example/api/v1/posts/' . $post['id'], $document['id']);
		self::assertSame('https://social.example/@alice', $document['attributedTo']);
		self::assertSame('hello federation', $document['content']);
	}

	public function testLdJsonIsNegotiatedTheSameWay(): void
	{
		$post = $this->createPost('alice', 'json ld');

		$response = $this->get($post['id'], 'application/ld+json');

		self::assertSame(200, $response->status);
		self::assertSame('Note', $response->decodedBody()['type']);
	}

	public function testTheNativeReadIsUnchangedWithoutAnActivityStreamsAccept(): void
	{
		$post = $this->createPost('alice', 'native shape');

		foreach ([null, 'text/html,application/xhtml+xml', 'application/json'] as $accept) {
			$response = $this->get($post['id'], $accept);

			self::assertSame(200, $response->status);
			self::assertArrayHasKey('post', $response->decodedBody());
			self::assertSame('native shape', $response->decodedBody()['post']['content']);
		}
	}

	public function testARestrictedPostStaysHiddenFromAnonymousActivityStreamsFetches(): void
	{
		$post = $this->createPost('alice', 'followers only', ['visibility' => 'followers']);

		self::assertSame(404, $this->get($post['id'], 'application/activity+json')->status);
		self::assertSame(
			200,
			$this->get($post['id'], 'application/activity+json', 'alice')->status,
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function createPost(string $authorId, string $content, array $overrides = []): array
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => $content] + $overrides, JSON_THROW_ON_ERROR),
			userId: $authorId,
		));

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));

		return $response->decodedBody()['post'];
	}

	private function get(string $postId, ?string $accept, ?string $userId = null): Response
	{
		return $this->app->handle(new Request(
			'GET',
			'/api/v1/posts/' . $postId,
			headers: $accept === null ? [] : ['Accept' => $accept],
			userId: $userId,
		));
	}
}
