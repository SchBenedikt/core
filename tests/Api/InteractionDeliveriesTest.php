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
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

use function array_column;
use function json_encode;
use function rawurlencode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/federation/deliveries` through the real kernel.
 *
 * The route is the owner's diagnostics view of outbound interaction
 * deliveries: it reads the durable record the worker advances, so a queued
 * Like still reports after its job completes — and a dead letter stays
 * visible until retention prunes it. The list is scoped to the session's
 * account; there is no parameter that names another subject.
 */
final class InteractionDeliveriesTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private const OBJECT = 'https://remote.example/notes/9';

	private Application $app;

	private InMemoryFollowingRepository $following;

	private InMemoryRemotePostRepository $remotePosts;

	protected function setUp(): void
	{
		$this->following = new InMemoryFollowingRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			httpClient: new FakeHttpClient(),
			signingKey: RsaKeyPair::generate(),
			followingRepository: $this->following,
			remotePostRepository: $this->remotePosts,
		);
	}

	public function testAnOutboundLikeAppearsInTheOwnersDeliveryList(): void
	{
		$this->seedFollowAndRemotePost();
		$this->like('alice');

		$response = $this->get('/api/v1/federation/deliveries', userId: 'alice');

		self::assertSame(200, $response->status);
		$deliveries = $response->decodedBody()['deliveries'];
		self::assertCount(1, $deliveries);
		self::assertSame('Like', $deliveries[0]['type']);
		self::assertSame('waiting', $deliveries[0]['state']);
		self::assertSame('remote.example', $deliveries[0]['host']);
		self::assertSame(self::ACTOR, $deliveries[0]['actor']);
		self::assertSame(self::OBJECT, $deliveries[0]['object']);
		self::assertNotSame('', $deliveries[0]['id']);
		self::assertNotSame('', $deliveries[0]['activity']);
	}

	public function testTheListIsScopedToTheSignedInAccount(): void
	{
		$this->seedFollowAndRemotePost();
		$this->like('alice');
		$this->like('bob');

		$alice = $this->get('/api/v1/federation/deliveries', userId: 'alice')->decodedBody()['deliveries'];
		$bob = $this->get('/api/v1/federation/deliveries', userId: 'bob')->decodedBody()['deliveries'];

		self::assertCount(1, $alice);
		self::assertCount(1, $bob);
		self::assertNotSame($alice[0]['id'], $bob[0]['id']);
	}

	public function testTheStateFilterAndLimitApply(): void
	{
		$this->seedFollowAndRemotePost();
		$this->like('alice');
		$this->like('alice'); // idempotent: still one delivery

		$all = $this->get('/api/v1/federation/deliveries', userId: 'alice')->decodedBody()['deliveries'];
		self::assertCount(1, $all);

		$waiting = $this->get('/api/v1/federation/deliveries', userId: 'alice', query: ['state' => 'waiting'])
			->decodedBody()['deliveries'];
		self::assertCount(1, $waiting);

		$abandoned = $this->get('/api/v1/federation/deliveries', userId: 'alice', query: ['state' => 'abandoned'])
			->decodedBody()['deliveries'];
		self::assertSame([], $abandoned);

		$limited = $this->get('/api/v1/federation/deliveries', userId: 'alice', query: ['limit' => '1'])
			->decodedBody()['deliveries'];
		self::assertCount(1, $limited);
	}

	public function testAnUnknownStateIsRejected(): void
	{
		$response = $this->get('/api/v1/federation/deliveries', userId: 'alice', query: ['state' => 'bogus']);

		self::assertSame(422, $response->status);
	}

	public function testTheListRequiresAuthentication(): void
	{
		$this->seedFollowAndRemotePost();
		$this->like('alice');

		self::assertSame(401, $this->get('/api/v1/federation/deliveries')->status);
	}

	public function testAnUndoAppearsAsItsOwnDelivery(): void
	{
		$this->seedFollowAndRemotePost();
		$this->like('alice');

		$unlike = $this->app->handle(new Request(
			'DELETE',
			'/api/v1/remote-posts/' . rawurlencode(self::OBJECT) . '/like',
			userId: 'alice',
		));
		self::assertSame(200, $unlike->status, (string) json_encode($unlike->decodedBody()));

		$types = array_column(
			$this->get('/api/v1/federation/deliveries', userId: 'alice')->decodedBody()['deliveries'],
			'type',
		);
		sort($types);
		self::assertSame(['Like', 'Undo'], $types);
	}

	private function seedFollowAndRemotePost(): void
	{
		$this->following->insert(new FollowedActor(
			id: 'follow-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		$this->following->insert(new FollowedActor(
			id: 'follow-2',
			localUserId: 'bob',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'A remote post',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: Visibility::Public,
		));
	}

	private function like(string $userId): Response
	{
		$response = $this->app->handle(new Request(
			'POST',
			'/api/v1/remote-posts/' . rawurlencode(self::OBJECT) . '/like',
			userId: $userId,
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));

		return $response;
	}

	/**
	 * @param array<string, string> $query
	 */
	private function get(string $path, ?string $userId = null, array $query = []): Response
	{
		return $this->app->handle(new Request('GET', $path, query: $query, userId: $userId));
	}
}
