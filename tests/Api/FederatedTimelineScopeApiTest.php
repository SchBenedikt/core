<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/**
 * `scope` on the public, hashtag and followed-tag timelines against the
 * real kernel.
 *
 * `local` (the default) lists only this instance's posts; `federated` lists
 * only already-imported remote posts; `all` merges both with a `source`
 * marker per row. An unknown scope is a 422, never a silent fallback.
 */
final class FederatedTimelineScopeApiTest extends TestCase
{
	private const ACTOR = 'https://elsewhere.example/users/carol';

	private Application $app;

	private MutableClock $clock;

	private InMemoryRemotePostRepository $remotePosts;

	protected function setUp(): void
	{
		$this->clock = new MutableClock();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			remotePostRepository: $this->remotePosts,
		);
	}

	public function testAnUnknownScopeIsRejectedOnEveryTimeline(): void
	{
		foreach ([
			'/api/v1/timelines/public',
			'/api/v1/timelines/tag/devops',
		] as $path) {
			$response = $this->app->handle(new Request('GET', $path, ['scope' => 'everything']));
			self::assertSame(422, $response->status, $path);
			self::assertSame('validation_failed', $response->decodedBody()['error']['code']);
		}

		$followed = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/followed_tags',
			['scope' => 'everything'],
			userId: 'alice',
		));
		self::assertSame(422, $followed->status);
		self::assertSame('validation_failed', $followed->decodedBody()['error']['code']);
	}

	public function testThePublicTimelineScopesLocalFederatedAndAll(): void
	{
		$local = $this->post('local #devops');
		$this->remotePosts->insert($this->remotePost(
			'https://elsewhere.example/activities/1',
			'https://elsewhere.example/notes/1',
			'remote #devops',
			'2026-11-11T10:30:00Z',
			hashtags: ['devops'],
		));
		// A followers-only import never enters the federated corpus.
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://elsewhere.example/activities/2',
			objectId: 'https://elsewhere.example/notes/2',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'followers only',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:31:00Z'),
			audience: Visibility::Followers,
		));

		$default = $this->app->handle(new Request('GET', '/api/v1/timelines/public'))->decodedBody();
		self::assertSame([$local], array_column($default['posts'], 'id'));
		self::assertSame('local', $default['posts'][0]['source']);

		$federated = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/public',
			['scope' => 'federated'],
		))->decodedBody();
		self::assertSame(
			['https://elsewhere.example/activities/1'],
			array_column($federated['posts'], 'id'),
		);
		self::assertSame('remote', $federated['posts'][0]['source']);
		self::assertSame('remote #devops', $federated['posts'][0]['content']);

		$all = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/public',
			['scope' => 'all'],
		))->decodedBody();
		self::assertSame(
			['https://elsewhere.example/activities/1', $local],
			array_column($all['posts'], 'id'),
		);
		self::assertSame(['remote', 'local'], array_column($all['posts'], 'source'));
	}

	public function testTheTagTimelineMergesScopes(): void
	{
		$local = $this->post('local #devops');
		$this->remotePosts->insert($this->remotePost(
			'https://elsewhere.example/activities/tag-1',
			'https://elsewhere.example/notes/tag-1',
			'remote #devops',
			'2026-11-11T10:30:00Z',
			hashtags: ['devops'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://elsewhere.example/activities/tag-2',
			'https://elsewhere.example/notes/tag-2',
			'remote #other',
			'2026-11-11T10:29:00Z',
			hashtags: ['other'],
		));

		$federated = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/tag/devops',
			['scope' => 'federated'],
		))->decodedBody();
		self::assertSame(
			['https://elsewhere.example/activities/tag-1'],
			array_column($federated['posts'], 'id'),
		);

		$all = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/tag/devops',
			['scope' => 'all'],
		))->decodedBody();
		self::assertSame(
			['https://elsewhere.example/activities/tag-1', $local],
			array_column($all['posts'], 'id'),
		);
	}

	public function testTheFollowedTagsTimelineIncludesRemotePosts(): void
	{
		$this->followTag('alice', 'devops');
		$local = $this->post('local #devops');
		$this->remotePosts->insert($this->remotePost(
			'https://elsewhere.example/activities/followed-1',
			'https://elsewhere.example/notes/followed-1',
			'remote #devops',
			'2026-11-11T10:30:00Z',
			hashtags: ['devops'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://elsewhere.example/activities/followed-2',
			'https://elsewhere.example/notes/followed-2',
			'remote #news',
			'2026-11-11T10:31:00Z',
			hashtags: ['news'],
		));

		$federated = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/followed_tags',
			['scope' => 'federated'],
			userId: 'alice',
		))->decodedBody();
		self::assertSame(
			['https://elsewhere.example/activities/followed-1'],
			array_column($federated['posts'], 'id'),
		);

		$all = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/followed_tags',
			['scope' => 'all'],
			userId: 'alice',
		))->decodedBody();
		self::assertSame(
			['https://elsewhere.example/activities/followed-1', $local],
			array_column($all['posts'], 'id'),
		);
	}

	private function post(string $content): string
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => $content], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $response->status, $response->body);
		$this->clock->advance(60);

		return $response->decodedBody()['post']['id'];
	}

	private function followTag(string $userId, string $tag): void
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/followed_tags',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['tag' => $tag], JSON_THROW_ON_ERROR),
			userId: $userId,
		));

		self::assertSame(201, $response->status, $response->body);
	}

	private function remotePost(
		string $activityId,
		string $objectId,
		string $content,
		string $publishedAt,
		array $hashtags = [],
	): RemotePost {
		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: $content,
			contentWarning: null,
			publishedAt: Time::parse($publishedAt),
			audience: Visibility::Public,
			hashtags: $hashtags,
		);
	}
}
