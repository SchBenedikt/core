<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_map;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET|POST|DELETE /api/v1/domain_hides` through the real kernel.
 *
 * A domain hide is a private per-reader rule: it suppresses that domain's
 * authors from the owner's home timeline without touching instance policy,
 * federation or what other readers see.
 */
final class DomainHideApiTest extends TestCase
{
	private const BOB = 'https://social.example/users/bob';

	private const CAROL = 'https://elsewhere.example/users/carol';

	private Application $app;

	private InMemoryHiddenDomainRepository $hides;

	private InMemoryFollowingRepository $following;

	private InMemoryRemotePostRepository $remotePosts;

	protected function setUp(): void
	{
		$this->hides = new InMemoryHiddenDomainRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			hiddenDomainRepository: $this->hides,
			followingRepository: $this->following,
			remotePostRepository: $this->remotePosts,
		);
	}

	public function testDomainHidesRequireAuthentication(): void
	{
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/domain_hides'))->status);
		self::assertSame(401, $this->app->handle(new Request(
			'POST',
			'/api/v1/domain_hides',
			headers: ['Content-Type' => 'application/json'],
			body: '{"domain":"bad.example"}',
		))->status);
		self::assertSame(401, $this->app->handle(new Request(
			'DELETE',
			'/api/v1/domain_hides/bad.example',
		))->status);
	}

	public function testHideNormalizesListsAndIsIdempotent(): void
	{
		$created = $this->hide('alice', 'HTTPS://Bad.Example./');
		self::assertSame(201, $created->status, (string) json_encode($created->decodedBody()));
		self::assertSame('bad.example', $created->decodedBody()['domain']);

		$again = $this->hide('alice', 'bad.example');
		self::assertSame(200, $again->status);
		self::assertSame('bad.example', $again->decodedBody()['domain']);
	}

	public function testHideRejectsMalformedDomains(): void
	{
		foreach (['', 'not a domain', 'https://', '-bad.example', 'bad..example', 42, null] as $input) {
			$response = $this->app->handle(new Request(
				'POST',
				'/api/v1/domain_hides',
				headers: ['Content-Type' => 'application/json'],
				body: json_encode(['domain' => $input], JSON_THROW_ON_ERROR),
				userId: 'alice',
			));

			self::assertSame(422, $response->status, (string) json_encode($input));
			self::assertSame('validation_failed', $response->decodedBody()['error']['code']);
		}

		self::assertSame([], $this->hides->domainsFor('alice'));
	}

	public function testUnicodeDomainsAreStoredAndMatchedInPunycode(): void
	{
		$created = $this->hide('alice', 'münchen.de');
		self::assertSame(201, $created->status, $created->body);
		self::assertSame('xn--mnchen-3ya.de', $created->decodedBody()['domain']);

		// Hiding the punycode spelling of the same domain is idempotent.
		$again = $this->hide('alice', 'xn--mnchen-3ya.de');
		self::assertSame(200, $again->status, $again->body);
		self::assertSame(['xn--mnchen-3ya.de'], $this->hides->domainsFor('alice'));
	}

	public function testListAndUnhideAreOwnerScopedAndNewestFirst(): void
	{
		$this->hide('alice', 'a.example');
		$this->hide('alice', 'b.example');
		$this->hide('carol', 'c.example');

		$list = $this->app->handle(new Request('GET', '/api/v1/domain_hides', userId: 'alice'));
		self::assertSame(200, $list->status);
		self::assertSame(
			['b.example', 'a.example'],
			array_column($list->decodedBody()['hides'], 'domain'),
		);

		$removed = $this->app->handle(new Request(
			'DELETE',
			'/api/v1/domain_hides/b.example',
			userId: 'alice',
		));
		self::assertSame(200, $removed->status);
		self::assertTrue($removed->decodedBody()['removed']);
		self::assertSame(['a.example'], $this->hides->domainsFor('alice'));

		$absent = $this->app->handle(new Request(
			'DELETE',
			'/api/v1/domain_hides/b.example',
			userId: 'alice',
		));
		self::assertSame(200, $absent->status);
		self::assertFalse($absent->decodedBody()['removed']);

		// Carol's hide is untouched by alice's unhide.
		self::assertSame(['c.example'], $this->hides->domainsFor('carol'));
	}

	public function testAHiddenDomainDisappearsFromTheOwnersHomeTimelineOnly(): void
	{
		$this->follow('alice', self::BOB);
		$this->follow('alice', self::CAROL);
		$this->remotePosts->insert($this->remotePost(
			'https://social.example/activities/1',
			'https://social.example/notes/1',
			self::BOB,
			'bob post',
			'2026-11-11T09:30:00Z',
		));
		$this->remotePosts->insert($this->remotePost(
			'https://elsewhere.example/activities/1',
			'https://elsewhere.example/notes/1',
			self::CAROL,
			'carol post',
			'2026-11-11T09:31:00Z',
		));

		$before = $this->feed('alice');
		self::assertSame(
			['carol post', 'bob post'],
			array_map(
				static fn (array $post): string => (string) $post['content'],
				$before->decodedBody()['posts'],
			),
		);

		$this->hide('alice', 'social.example');

		$after = $this->feed('alice');
		self::assertSame(
			['carol post'],
			array_map(
				static fn (array $post): string => (string) $post['content'],
				$after->decodedBody()['posts'],
			),
		);

		// Bob still sees both: a personal hide never changes other readers.
		$this->follow('bob', self::BOB);
		$this->follow('bob', self::CAROL);
		$bobFeed = $this->app->handle(new Request('GET', '/api/v1/timelines/home', userId: 'bob'));
		self::assertCount(2, $bobFeed->decodedBody()['posts']);

		$this->app->handle(new Request('DELETE', '/api/v1/domain_hides/social.example', userId: 'alice'));
		self::assertCount(2, $this->feed('alice')->decodedBody()['posts']);
	}

	private function hide(string $userId, string $domain): Response
	{
		return $this->app->handle(new Request(
			'POST',
			'/api/v1/domain_hides',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['domain' => $domain], JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}

	private function feed(string $userId): Response
	{
		return $this->app->handle(new Request('GET', '/api/v1/timelines/home', userId: $userId));
	}

	private function follow(string $localUserId, string $actorId): void
	{
		$this->following->insert(new FollowedActor(
			'follow-' . $localUserId . '-' . md5($actorId),
			$localUserId,
			$actorId,
			'https://remote.example/inbox',
			Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	private function remotePost(
		string $activityId,
		string $objectId,
		string $actorId,
		string $content,
		string $publishedAt,
	): RemotePost {
		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: $content,
			contentWarning: null,
			publishedAt: Time::parse($publishedAt),
		);
	}
}
