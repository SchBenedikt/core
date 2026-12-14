<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use ArrayObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function is_string;
use function json_encode;
use function parse_url;

use const JSON_THROW_ON_ERROR;

/**
 * Two real applications federating in memory, in both directions.
 *
 * Each side is a full `Application::inMemory` assembly — its own signing
 * key, actor directory, repositories, queue and worker. The only seam is
 * the HTTP client: signed POSTs are routed straight into the peer's inbox
 * handler, so signature verification, inbox processing, outbound signing
 * and the durable job queue are all the production code paths. What stays
 * host-side is the socket itself: a real deployment's HTTP client and its
 * host's inbox route termination.
 */
final class TwoApplicationFederationTest extends TestCase
{
	private const ALICE = 'alice';

	private const BOB = 'bob';

	private const A_BASE = 'https://a.example';

	private const B_BASE = 'https://b.example';

	private const ALICE_ACTOR = self::A_BASE . '/@alice';

	private const BOB_ACTOR = self::B_BASE . '/@bob';

	private const ALICE_KEY = self::ALICE_ACTOR . '#main-key';

	private const BOB_KEY = self::BOB_ACTOR . '#main-key';

	private const ALICE_INBOX = self::A_BASE . '/inbox';

	private const BOB_INBOX = self::B_BASE . '/inbox';

	private FrozenClock $clock;

	private RsaKeyPair $keyA;

	private RsaKeyPair $keyB;

	/** @var ArrayObject<string, Application> */
	private ArrayObject $peers;

	private HttpClient $http;

	private Application $appA;

	private Application $appB;

	private InMemoryFollowingRepository $followingA;

	private InMemoryFollowingRepository $followingB;

	private InMemoryRemotePostRepository $remotePostsA;

	private InMemoryRemotePostRepository $remotePostsB;

	private InMemoryReactionRepository $reactionsA;

	private InMemoryReactionRepository $reactionsB;

	private InMemoryInteractionDeliveryRepository $deliveriesA;

	private InMemoryInteractionDeliveryRepository $deliveriesB;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->keyA = RsaKeyPair::generate();
		$this->keyB = RsaKeyPair::generate();

		// The transport seam: a signed POST to a peer host is handed to that
		// peer's real inbox route; anything else is a transport failure.
		$this->peers = new ArrayObject();
		$this->http = new class($this->peers) implements BoundedHttpClient {
			public function __construct(private readonly ArrayObject $peers)
			{
			}

			public function request(
				string $method,
				string $url,
				array $headers = [],
				string $body = '',
				int $timeoutSeconds = 10,
			): HttpResponse {
				$host = parse_url($url, PHP_URL_HOST);
				$app = is_string($host) ? ($this->peers[$host] ?? null) : null;
				if (!$app instanceof Application) {
					throw new HttpClientException('No federation peer for ' . $url);
				}

				$path = parse_url($url, PHP_URL_PATH);
				$response = $app->handle(new Request(
					method: 'POST',
					path: is_string($path) && $path !== '' ? $path : '/',
					headers: $headers,
					body: $body,
				));

				return new HttpResponse($response->status, [], $response->body);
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

		$this->followingA = new InMemoryFollowingRepository();
		$this->followingB = new InMemoryFollowingRepository();
		$this->remotePostsA = new InMemoryRemotePostRepository();
		$this->remotePostsB = new InMemoryRemotePostRepository();
		$this->reactionsA = new InMemoryReactionRepository();
		$this->reactionsB = new InMemoryReactionRepository();
		$this->deliveriesA = new InMemoryInteractionDeliveryRepository();
		$this->deliveriesB = new InMemoryInteractionDeliveryRepository();

		$this->appA = $this->app(
			self::A_BASE,
			self::ALICE,
			$this->keyA,
			[
				self::BOB_KEY => new RemoteActor(
					self::BOB_ACTOR,
					self::BOB_KEY,
					self::BOB_INBOX,
					$this->keyB->publicKeyPem(),
				),
			],
			$this->followingA,
			$this->remotePostsA,
			$this->reactionsA,
			$this->deliveriesA,
		);

		$this->appB = $this->app(
			self::B_BASE,
			self::BOB,
			$this->keyB,
			[
				self::ALICE_KEY => new RemoteActor(
					self::ALICE_ACTOR,
					self::ALICE_KEY,
					self::ALICE_INBOX,
					$this->keyA->publicKeyPem(),
				),
			],
			$this->followingB,
			$this->remotePostsB,
			$this->reactionsB,
			$this->deliveriesB,
		);

		$this->peers['a.example'] = $this->appA;
		$this->peers['b.example'] = $this->appB;
	}

	/**
	 * @param array<string, RemoteActor> $actors key id => actor, for inbound signature checks
	 */
	private function app(
		string $base,
		string $user,
		RsaKeyPair $key,
		array $actors,
		InMemoryFollowingRepository $following,
		InMemoryRemotePostRepository $remotePosts,
		InMemoryReactionRepository $reactions,
		InMemoryInteractionDeliveryRepository $deliveries,
	): Application {
		return Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => $base,
			]]),
			localActors: new InMemoryActorDirectory([$user]),
			httpClient: $this->http,
			signingKey: $key,
			actorResolver: new InMemoryActorResolver($actors),
			followingRepository: $following,
			remotePostRepository: $remotePosts,
			reactionRepository: $reactions,
			interactionDeliveries: $deliveries,
		);
	}

	public function testFollowAcceptCreateLikeUndoRoundTripInBothDirections(): void
	{
		// Bob follows Alice: Follow B→A, auto-Accept A→B.
		$this->appB->following->follow(self::BOB, self::ALICE_ACTOR, self::ALICE_INBOX);
		$this->drain();

		self::assertSame(
			FollowState::Accepted,
			$this->followingB->find(self::BOB, self::ALICE_ACTOR)?->state,
		);

		// Alice follows Bob: Follow A→B, auto-Accept B→A.
		$this->appA->following->follow(self::ALICE, self::BOB_ACTOR, self::BOB_INBOX);
		$this->drain();

		self::assertSame(
			FollowState::Accepted,
			$this->followingA->find(self::ALICE, self::BOB_ACTOR)?->state,
		);

		// Alice posts: Create A→B, stored as a remote post on B.
		$post = $this->createPost($this->appA, self::ALICE, 'hello federation');
		$objectId = self::A_BASE . '/api/v1/posts/' . $post['id'];
		$this->drain();

		$remote = $this->remotePostsB->findPostByObjectId($objectId);
		self::assertNotNull($remote, 'B never stored Alice\'s Create.');

		// Bob likes Alice's post: Like B→A.
		$this->appB->reactions?->likeRemote(self::BOB, $objectId);
		$this->drain();
		self::assertSame(1, $this->likeCount($this->appA, $post['id']));

		// Bob undoes the like: Undo B→A, but the job dead-letters first.
		$this->appB->reactions?->unlikeRemote(self::BOB, $objectId);
		$undoJob = $this->deadLetterNext($this->appB);
		self::assertNotNull($undoJob);
		self::assertSame(1, $this->likeCount($this->appA, $post['id']));

		// The owner revives the dead letter through the API; the same job
		// id — and therefore the same Undo activity id — goes out again.
		$response = $this->appB->handle(new Request(
			method: 'POST',
			path: '/api/v1/federation/deliveries/' . $undoJob->id . '/retry',
			userId: self::BOB,
		));
		self::assertSame(200, $response->status, $response->body);

		$delivery = $this->deliveriesB->findByJobId($undoJob->id);
		self::assertSame(InteractionDeliveryState::Waiting, $delivery?->state);

		$this->drain();
		self::assertSame(0, $this->likeCount($this->appA, $post['id']));
		self::assertSame(
			InteractionDeliveryState::Delivered,
			$this->deliveriesB->findByJobId($undoJob->id)?->state,
		);
	}

	public function testTheRetryRouteHidesForeignAndUnknownDeliveries(): void
	{
		$this->appB->following->follow(self::BOB, self::ALICE_ACTOR, self::ALICE_INBOX);
		$this->drain();

		$post = $this->createPost($this->appA, self::ALICE, 'retry me');
		$objectId = self::A_BASE . '/api/v1/posts/' . $post['id'];
		$this->drain();
		$this->appB->reactions?->likeRemote(self::BOB, $objectId);
		$likeJob = $this->deadLetterNext($this->appB);
		self::assertNotNull($likeJob);

		// A stranger's id is a 404, exactly like an unknown one.
		self::assertSame(404, $this->appB->handle(new Request(
			method: 'POST',
			path: '/api/v1/federation/deliveries/' . $likeJob->id . '/retry',
			userId: self::ALICE,
		))->status);
		self::assertSame(404, $this->appB->handle(new Request(
			method: 'POST',
			path: '/api/v1/federation/deliveries/no-such-job/retry',
			userId: self::BOB,
		))->status);
		// A job that is not dead-lettered cannot be retried either.
		$pending = $this->appB->queue->push('test.pending', []);
		self::assertSame(404, $this->appB->handle(new Request(
			method: 'POST',
			path: '/api/v1/federation/deliveries/' . $pending->id . '/retry',
			userId: self::BOB,
		))->status);

		// The owner still can.
		self::assertSame(200, $this->appB->handle(new Request(
			method: 'POST',
			path: '/api/v1/federation/deliveries/' . $likeJob->id . '/retry',
			userId: self::BOB,
		))->status);
	}

	/**
	 * Runs both workers until neither queue has due work, so a delivery
	 * that queues its answer (Follow → Accept) still lands.
	 */
	private function drain(): void
	{
		for ($i = 0; $i < 10; $i++) {
			$this->appA->worker->runOnce(10);
			$this->appB->worker->runOnce(10);
			if ($this->appA->queue->pendingCount() === 0 && $this->appB->queue->pendingCount() === 0) {
				return;
			}
		}
	}

	/**
	 * Reserves and dead-letters the next pending job, returning it.
	 */
	private function deadLetterNext(Application $app): ?\AlohaSocial\Core\Jobs\Job
	{
		$reserved = $app->queue->reserve(10, $this->clock->now());
		$job = $reserved[0] ?? null;
		if ($job === null) {
			return null;
		}

		$app->queue->deadLetter($job, new RuntimeException('peer gone'), $this->clock->now());

		return $job;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function createPost(Application $app, string $userId, string $content): array
	{
		$response = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => $content, 'visibility' => 'public'], JSON_THROW_ON_ERROR),
			userId: $userId,
		));
		self::assertSame(201, $response->status, $response->body);

		return $response->decodedBody()['post'];
	}

	private function likeCount(Application $app, string $postId): int
	{
		$repository = $app === $this->appA ? $this->reactionsA : $this->reactionsB;

		return $repository->countsForPosts([$postId])[$postId]['likes'] ?? 0;
	}
}
