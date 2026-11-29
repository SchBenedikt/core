<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Contract;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\FollowActor;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use AlohaSocial\Core\Tests\Support\RemoteActors;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The public federation surface — actor URLs, the collections hanging off
 * them and the embeds a post carries — must behave identically no matter
 * which storage adapter the host assembled. Every case runs against the
 * in-memory application and against `Application::forHost()` on SQLite, so a
 * guarantee that only holds for one adapter fails here (issue #197).
 *
 * Intentional differences are asserted, not hidden: the core always answers
 * an actor URL with the ActivityStreams document — HTML rendering belongs to
 * the host — while a post URL content-negotiates between the API shape and
 * the dereferenceable Note.
 */
final class PublicSurfaceContractTest extends TestCase
{
	private const BASE = 'https://localhost:8080';

	private const ACTOR = self::BASE . '/@alice';

	private const ACTIVITY_JSON = 'application/activity+json; charset=utf-8';

	private static RsaKeyPair $key;

	private FrozenClock $clock;

	public static function setUpBeforeClass(): void
	{
		self::$key = RsaKeyPair::generate();
	}

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function backends(): iterable
	{
		yield 'in-memory' => ['in-memory'];
		yield 'pdo' => ['pdo'];
	}

	#[DataProvider('backends')]
	public function testTheActorDocumentIsCanonicalAndAlwaysActivityStreams(string $backend): void
	{
		$app = $this->app($backend);

		$document = $this->get($app, '/@alice')->decodedBody();

		self::assertSame(self::ACTOR, $document['id']);
		self::assertSame(self::ACTOR, $document['url']);
		self::assertSame(self::BASE . '/@alice/outbox', $document['outbox']);
		self::assertSame(self::BASE . '/@alice/followers', $document['followers']);
		self::assertSame(self::BASE . '/@alice/following', $document['following']);
		self::assertSame(self::BASE . '/@alice/featured', $document['featured']);

		// The published inboxes are the routes the manifest actually serves:
		// the personal one and the shared one a busy instance advertises.
		self::assertSame(self::BASE . '/inbox', $document['inbox']);
		self::assertSame(self::BASE . '/inbox/shared', $document['endpoints']['sharedInbox']);

		// HTML is the host's job: the core answers the actor URL with the
		// ActivityStreams document whatever the client asked for.
		$html = $app->handle(new Request('GET', '/@alice', headers: ['Accept' => 'text/html']));
		self::assertSame(200, $html->status);
		self::assertSame(self::ACTIVITY_JSON, $html->header('Content-Type'));
		self::assertSame($document, $html->decodedBody());
	}

	#[DataProvider('backends')]
	public function testBothInboxRoutesAreMountedAndFailClosed(string $backend): void
	{
		$app = $this->app($backend);

		foreach (['/inbox', '/inbox/shared'] as $path) {
			$response = $app->handle(new Request('POST', $path, body: '{}'));

			self::assertSame(401, $response->status, $path);
			self::assertSame('signature_required', $response->decodedBody()['error']['code'], $path);
		}
	}

	#[DataProvider('backends')]
	public function testActorRoutesTolerateTrailingSlashesAndRejectStrangers(string $backend): void
	{
		$app = $this->app($backend);

		$slashed = $app->handle(new Request('GET', '/@alice/'));
		self::assertSame(200, $slashed->status);
		self::assertSame(self::ACTOR, $slashed->decodedBody()['id']);

		foreach (['/@mallory', '/@mallory/followers', '/@mallory/outbox', '/@mallory/featured'] as $path) {
			$response = $app->handle(new Request('GET', $path));
			self::assertSame(404, $response->status, $path);
			self::assertSame('actor_not_found', $response->decodedBody()['error']['code'], $path);
		}
	}

	#[DataProvider('backends')]
	public function testThePostUrlContentNegotiatesBetweenApiAndNote(string $backend): void
	{
		$app = $this->app($backend);
		$id = $this->createPost($app, 'hello federation');

		$note = $app->handle(new Request(
			'GET',
			'/api/v1/posts/' . $id,
			headers: ['Accept' => 'application/activity+json'],
		));

		self::assertSame(200, $note->status);
		self::assertSame(self::ACTIVITY_JSON, $note->header('Content-Type'));
		$document = $note->decodedBody();
		self::assertSame('Note', $document['type']);
		self::assertSame(self::BASE . '/api/v1/posts/' . $id, $document['id']);
		self::assertSame(self::ACTOR, $document['attributedTo']);

		// The same URL without the ActivityStreams accept header stays the
		// API representation the timeline and clients already read.
		$api = $app->handle(new Request('GET', '/api/v1/posts/' . $id));
		self::assertSame(200, $api->status);
		self::assertArrayHasKey('post', $api->decodedBody());
	}

	#[DataProvider('backends')]
	public function testPrivatePostsAreNeitherDereferenceableNorListed(string $backend): void
	{
		$app = $this->app($backend);

		$publicId = $this->createPost($app, 'public note');
		$followersId = $this->createPost($app, 'followers only', 'followers');
		$directId = $this->createPost($app, 'direct note', 'direct', recipientIds: ['bob']);

		// A peer asking for the ActivityStreams object of a non-public post
		// gets the same 404 as for a post that does not exist.
		foreach ([$followersId, $directId] as $id) {
			$response = $app->handle(new Request(
				'GET',
				'/api/v1/posts/' . $id,
				headers: ['Accept' => 'application/activity+json'],
			));
			self::assertSame(404, $response->status, $id);
		}

		// The outbox enumerates only what may be listed publicly.
		$outbox = $app->handle(new Request('GET', '/@alice/outbox', ['page' => '1']));
		self::assertSame(200, $outbox->status);
		self::assertSame(1, $outbox->decodedBody()['totalItems']);
		$items = $outbox->decodedBody()['orderedItems'];
		self::assertCount(1, $items);
		self::assertSame('Create', $items[0]['type']);
		self::assertSame(self::BASE . '/api/v1/posts/' . $publicId, $items[0]['object']['id']);
	}

	#[DataProvider('backends')]
	public function testFollowersCollectionPagesWithCanonicalLinks(string $backend): void
	{
		$app = $this->app($backend);

		foreach (['bob', 'carol', 'dave'] as $name) {
			$this->clock->advance(10);
			$app->followers->follow(new FollowActor(
				'alice',
				'https://remote.example/users/' . $name,
				'https://remote.example/users/' . $name . '/inbox',
			));
		}

		$root = $this->get($app, '/@alice/followers', ['limit' => '2'])->decodedBody();
		self::assertSame('OrderedCollection', $root['type']);
		self::assertSame(self::BASE . '/@alice/followers', $root['id']);
		self::assertSame(3, $root['totalItems']);
		self::assertSame(self::BASE . '/@alice/followers?page=1&limit=2', $root['first']);

		$first = $this->get($app, '/@alice/followers', ['page' => '1', 'limit' => '2'])->decodedBody();
		self::assertSame('OrderedCollectionPage', $first['type']);
		self::assertSame(self::BASE . '/@alice/followers', $first['partOf']);
		self::assertSame(
			['https://remote.example/users/dave', 'https://remote.example/users/carol'],
			$first['orderedItems'],
		);
		self::assertSame(self::BASE . '/@alice/followers?page=2&limit=2', $first['next']);

		$second = $this->get($app, '/@alice/followers', ['page' => '2', 'limit' => '2'])->decodedBody();
		self::assertSame(['https://remote.example/users/bob'], $second['orderedItems']);
		self::assertSame(self::BASE . '/@alice/followers?page=1&limit=2', $second['prev']);
	}

	#[DataProvider('backends')]
	public function testTheFeaturedCollectionListsOnlyLivePublicPins(string $backend): void
	{
		$app = $this->app($backend);

		$pinned = $this->createPost($app, 'pinned one');
		$second = $this->createPost($app, 'pinned two');
		$unlisted = $this->createPost($app, 'not pinnable', 'unlisted');

		// The pin route itself refuses anything but a public post.
		self::assertSame(422, $this->pin($app, $unlisted)->status);

		self::assertSame(200, $this->pin($app, $pinned)->status);
		self::assertSame(200, $this->pin($app, $second)->status);

		$root = $this->get($app, '/@alice/featured')->decodedBody();
		self::assertSame('OrderedCollection', $root['type']);
		self::assertSame(self::BASE . '/@alice/featured', $root['id']);
		self::assertSame(2, $root['totalItems']);

		$page = $this->get($app, '/@alice/featured', ['page' => '1'])->decodedBody();
		self::assertSame('OrderedCollectionPage', $page['type']);
		self::assertSame(
			[
				self::BASE . '/api/v1/posts/' . $pinned,
				self::BASE . '/api/v1/posts/' . $second,
			],
			$page['orderedItems'],
		);

		// A pin is only a reference: deleting the post drops it from the
		// collection on the next read, on either adapter.
		$this->deletePost($app, $second);

		$after = $this->get($app, '/@alice/featured')->decodedBody();
		self::assertSame(1, $after['totalItems']);
	}

	#[DataProvider('backends')]
	public function testLinkEmbedsAreFetchedAndShownForPublicPostsOnly(string $backend): void
	{
		$http = new FakeHttpClient();
		$app = $this->app($backend, $http);

		$publicId = $this->createPost($app, 'read https://example.com/story');
		$privateId = $this->createPost($app, 'secret https://example.com/private', 'followers');

		// Scheduling is the privacy gate: only the public post queued a
		// preview fetch, so the private link can never leak to a third party.
		self::assertSame(1, $app->queue->pendingCount());

		$http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'text/html'],
			'<html><head><meta property="og:title" content="A title">'
				. '<meta property="og:description" content="A description"></head></html>',
		));

		self::assertSame(1, $app->worker->runOnce(10));
		self::assertCount(1, $http->requests);
		self::assertSame('https://example.com/story', $http->requests[0]['url']);

		$public = $this->get($app, '/api/v1/posts/' . $publicId)->decodedBody()['post'];
		self::assertSame('https://example.com/story', $public['link_card']['url']);
		self::assertSame('A title', $public['link_card']['title']);

		$private = $app->handle(new Request('GET', '/api/v1/posts/' . $privateId, userId: 'alice'));
		self::assertSame(200, $private->status);
		self::assertArrayNotHasKey('link_card', $private->decodedBody()['post']);
	}

	private function app(string $backend, ?FakeHttpClient $http = null): Application
	{
		$http ??= new FakeHttpClient();
		$actors = new InMemoryActorDirectory(['alice', 'bob']);
		$config = new ArrayConfig([
			'social' => [
				'instance.url' => self::BASE,
				'instance.name' => 'Aloha Social',
				'mastodon.api' => 'false',
				'atproto.publish' => 'false',
			],
		]);
		$resolver = new TestHostResolver([
			'example.com' => ['93.184.216.34'],
			'localhost' => ['127.0.0.1'],
		]);

		if ($backend === 'in-memory') {
			return Application::inMemory(
				clock: $this->clock,
				config: $config,
				httpClient: $http,
				signingKey: self::$key,
				localActors: $actors,
				actorResolver: new InMemoryActorResolver(),
				hostResolver: $resolver,
				remoteActors: RemoteActors::fetcher(),
			);
		}

		$database = TestDatabase::create();

		return Application::forHost(
			config: $config,
			database: $database,
			httpClient: $http,
			signingKey: self::$key,
			localActors: $actors,
			queue: new PdoJobQueue($database, $this->clock, new RandomIdGenerator()),
			activityLog: new PdoActivityLog($database),
			actorResolver: new InMemoryActorResolver(),
			blobStore: new InMemoryBlobStore(),
			clock: $this->clock,
			hostResolver: $resolver,
			remoteActors: RemoteActors::fetcher(),
		);
	}

	private function get(Application $app, string $path, array $query = []): Response
	{
		$response = $app->handle(new Request('GET', $path, $query));

		self::assertSame(200, $response->status, $path . ' -> ' . $response->status);

		return $response;
	}

	private function createPost(
		Application $app,
		string $content,
		string $visibility = 'public',
		array $recipientIds = [],
	): string {
		$body = ['content' => $content, 'visibility' => $visibility];
		if ($recipientIds !== []) {
			$body['recipient_ids'] = $recipientIds;
		}

		$response = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $response->status, $response->body);

		return $response->decodedBody()['post']['id'];
	}

	private function deletePost(Application $app, string $id): void
	{
		$response = $app->handle(new Request('DELETE', '/api/v1/posts/' . $id, userId: 'alice'));

		self::assertSame(204, $response->status);
	}

	private function pin(Application $app, string $postId): Response
	{
		return $app->handle(new Request('PUT', '/api/v1/pins/' . $postId, userId: 'alice'));
	}
}
