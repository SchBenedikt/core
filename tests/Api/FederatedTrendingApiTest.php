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
 * `GET /api/v1/trends/federated` against the real kernel.
 *
 * The endpoint is public, reports its scope and sample size, and validates
 * its kind and filter parameters instead of silently ignoring them.
 */
final class FederatedTrendingApiTest extends TestCase
{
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

	public function testHashtagTrendsArePublicAndReportScope(): void
	{
		for ($i = 0; $i < 3; $i++) {
			$this->post('federated ' . $i . ' #fediverse');
		}
		$this->post('unlisted #fediverse', 'unlisted', 'bob');

		$response = $this->app->handle(new Request('GET', '/api/v1/trends/federated'));

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertSame('hashtags', $body['kind']);
		self::assertSame(604800, $body['window_seconds']);
		self::assertSame(['local', 'remote'], $body['scope']['sources']);
		self::assertFalse($body['scope']['truncated']['remote']);
		self::assertSame(3, $body['sample']['posts']);
		self::assertFalse($body['sample']['sufficient']);
		self::assertSame(
			[['hashtag' => 'fediverse', 'uses' => 3, 'accounts' => 1, 'domains' => 1, 'score' => 1]],
			$body['trends'],
		);
	}

	public function testKindValidationAndBadLanguageAreClientErrors(): void
	{
		$badKind = $this->app->handle(new Request('GET', '/api/v1/trends/federated', ['kind' => 'emojis']));
		self::assertSame(422, $badKind->status);

		$badLanguage = $this->app->handle(new Request('GET', '/api/v1/trends/federated', ['lang' => '!!!']));
		self::assertSame(422, $badLanguage->status);
	}

	public function testAccountsAndLinksKindsAnswerThroughTheSameRoute(): void
	{
		$this->post('link https://example.com/a');
		$this->post('link again https://example.com/a');

		$links = $this->app->handle(new Request('GET', '/api/v1/trends/federated', ['kind' => 'links']));
		self::assertSame(200, $links->status);
		self::assertSame('https://example.com/a', $links->decodedBody()['trends'][0]['url']);

		$accounts = $this->app->handle(new Request('GET', '/api/v1/trends/federated', ['kind' => 'accounts']));
		self::assertSame(200, $accounts->status);
		self::assertSame('alice', $accounts->decodedBody()['trends'][0]['account']);
		self::assertSame(2, $accounts->decodedBody()['trends'][0]['uses']);
	}

	private function post(
		string $content,
		string $visibility = 'public',
		string $authorId = 'alice',
	): void {
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'visibility' => $visibility,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));

		self::assertSame(201, $response->status, $response->body);

		$this->clock->advance(60);
	}
}
