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
 * The neutral create route carries polls like the scheduled route:
 * `expires_in` counts from creation, one expiry is required, and a
 * malformed poll is a field error instead of a silently poll-less post.
 */
final class PostPollCreationTest extends TestCase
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

	public function testCreatesAPostWithAPollExpiringFromCreation(): void
	{
		$response = $this->create([
			'content' => 'Pick one',
			'poll' => [
				'options' => ['Yes', 'No'],
				'multiple' => true,
				'hide_totals' => true,
				'expires_in' => 3600,
			],
		]);

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		$poll = $response->decodedBody()['post']['poll'];
		self::assertSame(['Yes', 'No'], array_column($poll['options'], 'title'));
		self::assertSame([0, 0], array_column($poll['options'], 'votes_count'));
		self::assertTrue($poll['multiple']);
		self::assertTrue($poll['hide_totals']);
		self::assertSame('2026-11-11T11:00:00Z', $poll['expires_at']);
		self::assertSame(0, $poll['votes_count']);
		self::assertSame(0, $poll['voters_count']);
	}

	public function testCreatesAPollWithAnAbsoluteExpiry(): void
	{
		$response = $this->create([
			'content' => 'Absolute',
			'poll' => [
				'options' => ['A', 'B'],
				'expires_at' => '2026-11-12T10:00:00Z',
			],
		]);

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame('2026-11-12T10:00:00Z', $response->decodedBody()['post']['poll']['expires_at']);
	}

	public function testAPollWithoutAnExpiryIsAFieldError(): void
	{
		$response = $this->create([
			'content' => 'No expiry',
			'poll' => ['options' => ['A', 'B']],
		]);

		self::assertSame(422, $response->status);
		$fields = $response->decodedBody()['error']['fields'] ?? $response->decodedBody()['errors'] ?? [];
		self::assertArrayHasKey('poll', $fields);
	}

	public function testANonObjectPollIsAFieldError(): void
	{
		$response = $this->create([
			'content' => 'Broken',
			'poll' => 'yes-or-no',
		]);

		self::assertSame(422, $response->status);
		$fields = $response->decodedBody()['error']['fields'] ?? $response->decodedBody()['errors'] ?? [];
		self::assertArrayHasKey('poll', $fields);
	}

	public function testANullPollStaysAPollLessPost(): void
	{
		$response = $this->create([
			'content' => 'Plain',
			'poll' => null,
		]);

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		self::assertNull($response->decodedBody()['post']['poll']);
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private function create(array $extra): Response
	{
		return $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'x', ...$extra], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
	}
}
