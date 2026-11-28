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
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\FixedInboxResolver;
use PHPUnit\Framework\TestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/posts/{id}/delivery` through the real kernel.
 *
 * The route reports where a post's deliveries got to, read from the durable
 * delivery store the worker advances — not the live queue, whose completed
 * jobs are deleted. The 404 boundary is the same author-only rule as
 * `/source`: delivery state names remote inboxes and is nobody else's.
 */
final class PostDeliveryTest extends TestCase
{
	private FakeHttpClient $http;

	private Application $app;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			httpClient: $this->http,
			signingKey: RsaKeyPair::generate(),
			inboxResolver: new FixedInboxResolver([
				'https://remote.example/inbox',
				'https://other.example/users/bob/inbox',
			]),
		);
	}

	public function testAQueuedPostReportsWaitingDeliveriesPerHost(): void
	{
		$post = $this->createPost('alice', 'on its way');

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/delivery', userId: 'alice');

		self::assertSame(200, $response->status);
		$delivery = $response->decodedBody()['delivery'];
		self::assertSame(2, $delivery['total']);
		self::assertSame(2, $delivery['waiting']);
		self::assertSame(0, $delivery['delivered']);

		$hosts = array_column($delivery['instances'], 'host');
		sort($hosts);
		self::assertSame(['other.example', 'remote.example'], $hosts);
		foreach ($delivery['instances'] as $instance) {
			self::assertSame('waiting', $instance['state']);
		}
	}

	public function testACompletedDeliveryStillCountsAfterTheJobIsGone(): void
	{
		$post = $this->createPost('alice', 'delivered');
		$this->app->worker->runOnce(10);
		self::assertSame(0, $this->app->queue->pendingCount());

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/delivery', userId: 'alice');

		self::assertSame(200, $response->status);
		$delivery = $response->decodedBody()['delivery'];
		self::assertSame(2, $delivery['delivered']);
		self::assertSame(0, $delivery['waiting']);
		foreach ($delivery['instances'] as $instance) {
			self::assertSame('delivered', $instance['state']);
			self::assertSame(1, $instance['tries']);
		}
	}

	public function testAFailedDeliveryReportsTheRetryState(): void
	{
		$this->http->queueResponse(new \AlohaSocial\Core\Platform\Http\HttpResponse(503));
		$this->http->queueResponse(new \AlohaSocial\Core\Platform\Http\HttpResponse(503));
		$post = $this->createPost('alice', 'retry me');
		$this->app->worker->runOnce(10);

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/delivery', userId: 'alice');

		self::assertSame(200, $response->status);
		$delivery = $response->decodedBody()['delivery'];
		self::assertSame(2, $delivery['failing']);
		self::assertNotSame(0, $delivery['total']);
	}

	public function testTheDeliveryStateIs404ForEverybodyElse(): void
	{
		$post = $this->createPost('alice', 'not yours');

		self::assertSame(404, $this->get('/api/v1/posts/' . $post['id'] . '/delivery')->status);
		self::assertSame(404, $this->get(
			'/api/v1/posts/' . $post['id'] . '/delivery',
			userId: 'bob',
		)->status);
	}

	public function testADeletedPostHasNoDeliveryState(): void
	{
		$post = $this->createPost('alice', 'gone');
		$this->app->handle(new Request('DELETE', '/api/v1/posts/' . $post['id'], userId: 'alice'));

		self::assertSame(404, $this->get('/api/v1/posts/' . $post['id'] . '/delivery', userId: 'alice')->status);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function createPost(string $authorId, string $content): array
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => $content], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));

		return $response->decodedBody()['post'];
	}

	private function get(string $path, ?string $userId = null): Response
	{
		return $this->app->handle(new Request('GET', $path, userId: $userId));
	}
}
