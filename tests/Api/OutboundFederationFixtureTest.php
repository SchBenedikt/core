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
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use AlohaSocial\Core\Tests\Support\RemoteActors;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function count;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function str_replace;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Recorded outbound ActivityPub wire fixtures and their replay.
 *
 * The inbound half of federation is covered by captured Mastodon, Pixelfed,
 * Misskey and PeerTube documents in {@see FederationInteropTest}; this test
 * pins the other direction: the exact activity documents the core puts on
 * the wire for a Like, its Undo, an Announce, its Undo and a reply Create.
 *
 * Generation runs the real outbound path — service call, durable queue,
 * signed HTTP delivery — against a recording transport, so the fixtures
 * cannot drift from what a peer actually receives. Replay feeds each
 * recorded document back through a second application's real signed inbox
 * and asserts the resulting peer-side state, which is the deterministic
 * half of interoperability coverage that needs no live peer. A real
 * Mastodon/Pixelfed instance remains the external leg tracked by the
 * federation interoperability issue.
 *
 * After an intentional wire-format change regenerate the fixtures with:
 *
 *     ALOHASOCIAL_OUTBOUND_UPDATE=1 vendor/bin/phpunit --filter OutboundFederationFixtureTest
 */
final class OutboundFederationFixtureTest extends TestCase
{
	private const ALICE = 'alice';

	private const BOB = 'bob';

	private const A_BASE = 'https://a.example';

	private const B_BASE = 'https://b.example';

	private const ALICE_ACTOR = self::A_BASE . '/@alice';

	private const BOB_ACTOR = self::B_BASE . '/@bob';

	private const ALICE_KEY = self::ALICE_ACTOR . '#main-key';

	private const ALICE_INBOX = self::A_BASE . '/inbox';

	private const BOB_INBOX = self::B_BASE . '/inbox';

	/**
	 * The remote post alice reacts to. Its id embeds the same `{{post_id}}`
	 * token the replay substitutes with the receiver's real post id, so the
	 * recorded documents stay identifier-agnostic like the API contract
	 * fixtures.
	 */
	private const TARGET_POST = self::B_BASE . '/api/v1/posts/{{post_id}}';

	/** Stands in for the reply's own generated post id at replay time. */
	private const REPLY_ID = 'a1b2c3d4e5f6a7b8c9d0e1f2';

	private const FIXTURE_DIR = __DIR__ . '/../Fixtures/outbound';

	private const UPDATE_ENV = 'ALOHASOCIAL_OUTBOUND_UPDATE';

	private FrozenClock $clock;

	private RsaKeyPair $keyA;

	private RsaKeyPair $keyB;

	/** @var list<array{url: string, body: string}> */
	private array $recorded = [];

	private Application $sender;

	private Application $receiver;

	private InMemoryRemotePostRepository $receiverRemotePosts;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->keyA = RsaKeyPair::generate();
		$this->keyB = RsaKeyPair::generate();
		$this->recorded = [];

		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://b.example/activities/1',
			objectId: self::TARGET_POST,
			actorId: self::BOB_ACTOR,
			kind: RemotePostKind::Post,
			content: 'a remote public post',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: Visibility::Public,
		));

		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-1',
			localUserId: self::ALICE,
			actorId: self::BOB_ACTOR,
			inboxUrl: self::BOB_INBOX,
			followedAt: new DateTimeImmutable('2026-11-11T09:30:00Z'),
		));

		// The sender's transport records every signed delivery instead of
		// opening a socket; the queue still runs the production send path.
		$recorded = &$this->recorded;
		$http = new class($recorded) implements BoundedHttpClient {
			/** @param list<array{url: string, body: string}> $recorded */
			public function __construct(private array &$recorded)
			{
			}

			public function request(
				string $method,
				string $url,
				array $headers = [],
				string $body = '',
				int $timeoutSeconds = 10,
			): HttpResponse {
				$this->recorded[] = ['url' => $url, 'body' => $body];

				return new HttpResponse(202, [], '{"status":"accepted"}');
			}

			public function requestBounded(
				string $method,
				string $url,
				array $headers = [],
				string $body = '',
				int $timeoutSeconds = 10,
				int $maxBytes = 1_048_576,
				array $resolvedIps = [],
			): HttpResponse {
				return $this->request($method, $url, $headers, $body, $timeoutSeconds);
			}
		};

		$this->sender = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => self::A_BASE,
			]]),
			localActors: new InMemoryActorDirectory([self::ALICE]),
			httpClient: $http,
			signingKey: $this->keyA,
			remotePostRepository: $remotePosts,
			remoteActors: RemoteActors::fetcher(new RemoteActor(
				self::BOB_ACTOR,
				self::BOB_ACTOR . '#main-key',
				self::BOB_INBOX,
				$this->keyB->publicKeyPem(),
			)),
			followingRepository: $following,
		);

		$this->receiverRemotePosts = new InMemoryRemotePostRepository();
		$this->receiver = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => self::B_BASE,
			]]),
			localActors: new InMemoryActorDirectory([self::BOB]),
			httpClient: new FakeHttpClient(),
			signingKey: $this->keyB,
			actorResolver: new InMemoryActorResolver([
				self::ALICE_KEY => new RemoteActor(
					self::ALICE_ACTOR,
					self::ALICE_KEY,
					self::ALICE_INBOX,
					$this->keyA->publicKeyPem(),
				),
			]),
			remoteActors: RemoteActors::fetcher(new RemoteActor(
				self::ALICE_ACTOR,
				self::ALICE_KEY,
				self::ALICE_INBOX,
				$this->keyA->publicKeyPem(),
			)),
			remotePostRepository: $this->receiverRemotePosts,
		);
	}

	/**
	 * The recorded documents must equal the committed fixtures byte for
	 * byte after JSON normalization; a drift means the wire format changed
	 * and peers deserve a deliberate fixture update, not a silent one.
	 */
	public function testOutboundActivitiesMatchRecordedFixtures(): void
	{
		$reactions = $this->sender->reactions;
		self::assertNotNull($reactions);

		$reactions->likeRemote(self::ALICE, self::TARGET_POST);
		$this->drainSender();
		$like = $this->lastActivity('Like');

		$reactions->unlikeRemote(self::ALICE, self::TARGET_POST);
		$this->drainSender();
		$undoLike = $this->lastActivity('Undo');

		$reactions->boostRemote(self::ALICE, self::TARGET_POST);
		$this->drainSender();
		$announce = $this->lastActivity('Announce');

		$reactions->unboostRemote(self::ALICE, self::TARGET_POST);
		$this->drainSender();
		$undoAnnounce = $this->lastActivity('Undo');

		$replyId = $this->createRemoteReply();
		$this->drainSender();
		$create = $this->lastActivity('Create');

		// The reply's own post id is generated per run; pin it to a token so
		// the fixture stays stable while the replay substitutes a concrete id.
		$create = $this->normalizeReplyId($create, $replyId);

		$recorded = [
			'like' => $like,
			'undo-like' => $undoLike,
			'announce' => $announce,
			'undo-announce' => $undoAnnounce,
			'create-reply' => $create,
		];

		foreach ($recorded as $name => $activity) {
			if (getenv(self::UPDATE_ENV) === '1') {
				$this->writeFixture($name, $activity);

				continue;
			}

			self::assertSame(
				$this->fixture($name),
				$activity,
				'The outbound ' . $name . ' activity drifted from the recorded wire fixture. '
				. 'If the change is intentional, regenerate with ' . self::UPDATE_ENV . '=1.',
			);
		}
	}

	/**
	 * Every recorded document is replayed through a fresh receiver's real
	 * signed inbox. Peer-side state — not a 202 — is the assertion: the
	 * like counts once and survives a retransmission, each Undo removes
	 * exactly its own activity, the announce becomes a stored boost, and
	 * the reply threads under the local parent.
	 */
	public function testRecordedActivitiesReplayIntoAFreshInbox(): void
	{
		$postId = $this->createReceiverPost();
		$targetObject = self::B_BASE . '/api/v1/posts/' . $postId;

		$this->replay('like', $postId);
		$this->assertFavouriteCount($postId, 1);

		// A retransmission of the same activity id is one reaction.
		$this->replay('like', $postId);
		$this->assertFavouriteCount($postId, 1);

		$this->replay('undo-like', $postId);
		$this->assertFavouriteCount($postId, 0);

		$this->replay('announce', $postId);
		self::assertCount(1, $this->receiverRemotePosts->boostsForObject($targetObject));

		$this->replay('undo-announce', $postId);
		self::assertCount(0, $this->receiverRemotePosts->boostsForObject($targetObject));

		$this->replay('create-reply', $postId);
		$reply = $this->receiverRemotePosts->findPostByObjectId(
			self::A_BASE . '/api/v1/posts/' . self::REPLY_ID,
		);
		self::assertNotNull($reply, 'The receiver never stored the reply Create.');
		self::assertSame($targetObject, $reply->inReplyToId);
	}

	/**
	 * Runs the sender's queue until every delivery job has been attempted.
	 */
	private function drainSender(): void
	{
		for ($i = 0; $i < 20; $i++) {
			$this->sender->worker->runOnce(10);
			if ($this->sender->queue->pendingCount() === 0) {
				return;
			}
		}

		throw new RuntimeException('Sender queue did not drain.');
	}

	/**
	 * The activity document of the most recent recorded delivery, asserted
	 * to be addressed to the peer's inbox.
	 *
	 * @return array<string, mixed>
	 */
	private function lastActivity(string $expectedType): array
	{
		$last = $this->recorded[array_key_last($this->recorded)] ?? null;
		if ($last === null) {
			throw new RuntimeException('No delivery was recorded for ' . $expectedType . '.');
		}

		self::assertSame(self::BOB_INBOX, $last['url']);

		$activity = json_decode($last['body'], true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($activity) || ($activity['type'] ?? null) !== $expectedType) {
			throw new RuntimeException('Expected a ' . $expectedType . ' delivery, got: ' . $last['body']);
		}

		return $activity;
	}

	/**
	 * Alice replies to the remote post through the regular write path; the
	 * Create is delivered to the parent's author.
	 */
	private function createRemoteReply(): string
	{
		$response = $this->sender->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			userId: self::ALICE,
			headers: ['Content-Type' => 'application/json'],
			body: (string) json_encode([
				'content' => 'a remote reply',
				'in_reply_to_id' => self::TARGET_POST,
			], JSON_THROW_ON_ERROR),
		));

		self::assertLessThan(300, $response->status, $response->body);
		$body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		$id = $body['post']['id'] ?? null;
		if (!is_string($id) || $id === '') {
			throw new RuntimeException('Reply create returned no post id: ' . $response->body);
		}

		return $id;
	}

	/**
	 * Bob's local post on the receiver — the object every recorded
	 * interaction targets.
	 */
	private function createReceiverPost(): string
	{
		$response = $this->receiver->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			userId: self::BOB,
			headers: ['Content-Type' => 'application/json'],
			body: (string) json_encode([
				'content' => 'the post alice interacts with',
				'visibility' => 'public',
			], JSON_THROW_ON_ERROR),
		));

		self::assertLessThan(300, $response->status, $response->body);
		$body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		$id = $body['post']['id'] ?? null;
		if (!is_string($id) || $id === '') {
			throw new RuntimeException('Receiver post create returned no id: ' . $response->body);
		}

		return $id;
	}

	/**
	 * Sign and deliver one recorded fixture through the receiver's real
	 * inbox route: signature verification, replay log and dispatch all run.
	 */
	private function replay(string $name, string $postId): void
	{
		$raw = file_get_contents(self::fixturePath($name));
		if ($raw === false) {
			throw new RuntimeException('Missing outbound fixture: ' . $name);
		}

		$raw = str_replace(['{{post_id}}', '{{reply_id}}'], [$postId, self::REPLY_ID], $raw);
		$document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		$activity = $document['activity'] ?? null;
		if (!is_array($activity)) {
			throw new RuntimeException('Malformed outbound fixture: ' . $name);
		}

		$body = (string) json_encode($activity, JSON_THROW_ON_ERROR);
		$headers = HttpSignature::sign(
			$this->keyA,
			self::ALICE_KEY,
			'POST',
			'/inbox',
			(string) parse_url(self::B_BASE, PHP_URL_HOST),
			$body,
			$this->clock->now(),
		);

		$response = $this->receiver->handle(new Request(
			method: 'POST',
			path: '/inbox',
			headers: $headers,
			body: $body,
		));

		self::assertSame(202, $response->status, $name . ': ' . $response->body);
	}

	private function assertFavouriteCount(string $postId, int $expected): void
	{
		$response = $this->receiver->handle(new Request(
			method: 'GET',
			path: '/api/v1/posts/' . $postId,
		));
		self::assertSame(200, $response->status, $response->body);

		$body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(
			$expected,
			$body['post']['interactions']['favourites_count'] ?? null,
			'Unexpected favourite count for ' . $postId,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function fixture(string $name): array
	{
		$raw = file_get_contents(self::fixturePath($name));
		if ($raw === false) {
			throw new RuntimeException('Missing outbound fixture: ' . $name);
		}

		$document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		$activity = $document['activity'] ?? null;
		if (!is_array($activity)) {
			throw new RuntimeException('Malformed outbound fixture: ' . $name);
		}

		return $activity;
	}

	private static function fixturePath(string $name): string
	{
		return self::FIXTURE_DIR . '/' . $name . '.json';
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function writeFixture(string $name, array $activity): void
	{
		$path = self::fixturePath($name);
		$encoded = json_encode(
			['name' => $name, 'activity' => $activity],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
		) . "\n";

		if (!is_dir(self::FIXTURE_DIR) && !mkdir(self::FIXTURE_DIR, 0775, true) && !is_dir(self::FIXTURE_DIR)) {
			throw new RuntimeException('Cannot create fixture directory: ' . self::FIXTURE_DIR);
		}
		if (file_put_contents($path, $encoded) === false) {
			throw new RuntimeException('Cannot write outbound fixture: ' . $path);
		}
	}

	/**
	 * @param array<string, mixed> $activity
	 *
	 * @return array<string, mixed>
	 */
	private function normalizeReplyId(array $activity, string $replyId): array
	{
		$encoded = json_encode($activity, JSON_THROW_ON_ERROR);
		$encoded = str_replace($replyId, '{{reply_id}}', $encoded);

		return json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
	}
}
