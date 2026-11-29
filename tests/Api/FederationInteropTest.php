<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_values;
use function file_get_contents;
use function json_decode;
use function json_encode;
use function rawurlencode;
use function str_replace;

use const JSON_THROW_ON_ERROR;

/**
 * Realistic Mastodon and Pixelfed payloads through the signed inbox.
 *
 * The fixtures under tests/Fixtures are captured ActivityPub documents, not
 * hand-minimised shapes: full @context blocks, atomUri/conversation fields,
 * contentMap, cc follower collections and Mention tags. Every test signs the
 * fixture with the peer's own key and asserts on stored rows and counts, so a
 * 202 that stores nothing fails here.
 */
final class FederationInteropTest extends TestCase
{
	private const CAROL = 'https://mastodon.example/users/carol';

	private const CAROL_KEY = 'https://mastodon.example/users/carol#main-key';

	private const CAROL_INBOX = 'https://mastodon.example/users/carol/inbox';

	private const DAN = 'https://pixelfed.example/users/dan';

	private const DAN_KEY = 'https://pixelfed.example/users/dan#main-key';

	private const DAN_INBOX = 'https://pixelfed.example/users/dan/inbox';

	private const LOCAL_ACTOR = 'https://localhost:8080/@alice';

	private const FIXTURES = __DIR__ . '/../Fixtures';

	private static RsaKeyPair $carolKey;

	private static RsaKeyPair $danKey;

	private static RsaKeyPair $localKey;

	private FrozenClock $clock;

	private InMemoryReactionRepository $reactions;

	private InMemoryNotificationRepository $notifications;

	private InMemoryFollowingRepository $following;

	private InMemoryRemotePostRepository $remotePosts;

	private Application $app;

	public static function setUpBeforeClass(): void
	{
		self::$carolKey = RsaKeyPair::generate();
		self::$danKey = RsaKeyPair::generate();
		self::$localKey = RsaKeyPair::generate();
	}

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->reactions = new InMemoryReactionRepository();
		$this->notifications = new InMemoryNotificationRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->app = $this->app();
	}

	public function testMastodonLikeAndEmbeddedUndoLikeRoundTrip(): void
	{
		$post = $this->post();
		$noteUrl = $this->noteUrl($post->id);

		$like = $this->fixture('mastodon-like.json', ['{{LOCAL_NOTE_URL}}' => $noteUrl]);
		self::assertSame(202, $this->deliverCarol($like)->status);
		self::assertSame(1, $this->likeCount($post));

		$notifications = $this->notifications->listFor('alice', 10);
		self::assertCount(1, $notifications);
		self::assertSame('favourite', $notifications[0]->type->value);
		self::assertSame(self::CAROL, $notifications[0]->actorId);

		$undo = $this->fixture('mastodon-undo-like.json', ['{{LOCAL_NOTE_URL}}' => $noteUrl]);
		self::assertSame(202, $this->deliverCarol($undo)->status);
		self::assertSame(0, $this->likeCount($post));
	}

	public function testMastodonUndoLikeByActivityIdRemovesTheReaction(): void
	{
		$post = $this->post();
		$noteUrl = $this->noteUrl($post->id);

		$like = $this->fixture('mastodon-like.json', ['{{LOCAL_NOTE_URL}}' => $noteUrl]);
		self::assertSame(202, $this->deliverCarol($like)->status);

		// A peer that only references the Like activity id still undoes it.
		$undo = $this->fixture('mastodon-undo-like-by-id.json');
		self::assertSame(202, $this->deliverCarol($undo)->status);
		self::assertSame(0, $this->likeCount($post));
	}

	public function testPixelfedLikeIsIdempotentAcrossRetransmissionAndUndoable(): void
	{
		$post = $this->post();
		$noteUrl = $this->noteUrl($post->id);

		$like = $this->fixture('pixelfed-like.json', ['{{LOCAL_NOTE_URL}}' => $noteUrl]);
		self::assertSame(202, $this->deliverDan($like)->status);

		// A peer retry mints a fresh activity id for the same reaction.
		$retry = $like;
		$retry['id'] = 'https://pixelfed.example/users/dan/activities/120000000000000001-retry';
		self::assertSame(202, $this->deliverDan($retry)->status);
		self::assertSame(1, $this->likeCount($post));

		$undo = [
			'id' => 'https://pixelfed.example/users/dan/activities/120000000000000002',
			'type' => 'Undo',
			'actor' => self::DAN,
			'object' => $like,
		];
		self::assertSame(202, $this->deliverDan($undo)->status);
		self::assertSame(0, $this->likeCount($post));
	}

	public function testMastodonAnnounceOfLocalPostBoostsAndUnannounceRemovesIt(): void
	{
		$post = $this->post();
		$noteUrl = $this->noteUrl($post->id);

		$announce = $this->fixture('mastodon-announce.json', ['{{LOCAL_NOTE_URL}}' => $noteUrl]);
		self::assertSame(202, $this->deliverCarol($announce)->status);

		$boosts = $this->remotePosts->boostsForObject($noteUrl);
		self::assertCount(1, $boosts);
		self::assertSame(self::CAROL, $boosts[0]->actorId);
		self::assertSame(RemotePostKind::Boost, $boosts[0]->kind);

		$notifications = $this->notifications->listFor('alice', 10);
		self::assertCount(1, $notifications);
		self::assertSame('reblog', $notifications[0]->type->value);
		self::assertSame(self::CAROL, $notifications[0]->actorId);

		$unannounce = $this->fixture('mastodon-undo-announce.json');
		self::assertSame(202, $this->deliverCarol($unannounce)->status);

		self::assertSame([], $this->remotePosts->boostsForObject($noteUrl));
		$stored = $this->remotePosts->findByActivityId('https://mastodon.example/users/carol/statuses/115000000000000001/activity');
		self::assertNotNull($stored);
		self::assertNotNull($stored->deletedAt);
	}

	public function testMastodonReplyToLocalPostThreadsAndNotifiesTheAuthor(): void
	{
		$post = $this->post();
		$noteUrl = $this->noteUrl($post->id);

		$reply = $this->fixture('mastodon-create-reply.json', [
			'{{LOCAL_NOTE_URL}}' => $noteUrl,
			'{{LOCAL_ACTOR_URL}}' => self::LOCAL_ACTOR,
		]);
		self::assertSame(202, $this->deliverCarol($reply)->status);

		$stored = $this->remotePosts->findPostByObjectId('https://mastodon.example/users/carol/statuses/115000000000000010');
		self::assertNotNull($stored);
		self::assertSame($noteUrl, $stored->inReplyToId);
		self::assertSame(Visibility::Public, $stored->audience);

		$notifications = $this->notifications->listFor('alice', 10);
		self::assertCount(1, $notifications);
		self::assertSame('mention', $notifications[0]->type->value);
		self::assertSame(self::CAROL, $notifications[0]->actorId);
	}

	public function testMastodonReplyWithAListShapedInReplyToStillThreads(): void
	{
		$post = $this->post();
		$noteUrl = $this->noteUrl($post->id);

		// AS2 permits inReplyTo to be a list of references; real peers send it.
		$reply = $this->fixture('mastodon-create-reply.json', [
			'{{LOCAL_NOTE_URL}}' => $noteUrl,
			'{{LOCAL_ACTOR_URL}}' => self::LOCAL_ACTOR,
		]);
		$reply['object']['inReplyTo'] = [
			$noteUrl,
			'https://mastodon.example/users/carol/statuses/115000000000000009',
		];

		// An unfollowed actor still passes the addressed-reply gate: the list
		// must resolve to the local parent just like the string form does.
		self::assertSame(202, $this->deliverCarol($reply)->status);

		$stored = $this->remotePosts->findPostByObjectId('https://mastodon.example/users/carol/statuses/115000000000000010');
		self::assertNotNull($stored);
		self::assertSame($noteUrl, $stored->inReplyToId);
	}

	public function testPixelfedCreateAndRepliesReachTheFollowerTimeline(): void
	{
		$this->follow('alice', self::DAN);

		$create = $this->fixture('pixelfed-create.json');
		self::assertSame(202, $this->deliverDan($create)->status);

		$feed = $this->app->handle(new Request('GET', '/api/v1/timelines/home', userId: 'alice'));
		self::assertSame(200, $feed->status);
		$posts = $feed->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('https://pixelfed.example/users/dan/statuses/120000000000000010/activity', $posts[0]['id']);

		$reply = $this->fixture('pixelfed-create-reply.json');
		self::assertSame(202, $this->deliverDan($reply)->status);

		$nested = $this->fixture('pixelfed-create-nested-reply.json');
		self::assertSame(202, $this->deliverDan($nested)->status);

		$first = $this->remotePosts->findPostByObjectId('https://pixelfed.example/users/dan/statuses/120000000000000011');
		self::assertNotNull($first);
		self::assertSame('https://pixelfed.example/users/dan/statuses/120000000000000010', $first->inReplyToId);

		$second = $this->remotePosts->findPostByObjectId('https://pixelfed.example/users/dan/statuses/120000000000000012');
		self::assertNotNull($second);
		self::assertSame('https://pixelfed.example/users/dan/statuses/120000000000000011', $second->inReplyToId);

		$feedWithReplies = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			['hide_replies' => 'false'],
			userId: 'alice',
		));
		self::assertSame(200, $feedWithReplies->status);
		self::assertCount(3, $feedWithReplies->decodedBody()['posts']);
	}

	public function testUnfollowedRepliesThreadThroughCachedRemoteParents(): void
	{
		// Dan is not followed; the parent chain is already cached and public,
		// which is what makes the replies "addressed" rather than unsolicited.
		$this->remotePosts->insert(new RemotePost(
			'https://pixelfed.example/users/dan/statuses/120000000000000010/activity',
			'https://pixelfed.example/users/dan/statuses/120000000000000010',
			self::DAN,
			RemotePostKind::Post,
			'A Pixelfed photo post',
			null,
			Time::parse('2026-11-11T10:07:00Z'),
			objectAuthorId: self::DAN,
			audience: Visibility::Public,
		));

		$reply = $this->fixture('pixelfed-create-reply.json');
		self::assertSame(202, $this->deliverDan($reply)->status);

		$nested = $this->fixture('pixelfed-create-nested-reply.json');
		self::assertSame(202, $this->deliverDan($nested)->status);

		$first = $this->remotePosts->findPostByObjectId('https://pixelfed.example/users/dan/statuses/120000000000000011');
		self::assertNotNull($first);
		self::assertSame('https://pixelfed.example/users/dan/statuses/120000000000000010', $first->inReplyToId);

		$second = $this->remotePosts->findPostByObjectId('https://pixelfed.example/users/dan/statuses/120000000000000012');
		self::assertNotNull($second);
		self::assertSame('https://pixelfed.example/users/dan/statuses/120000000000000011', $second->inReplyToId);
	}

	private function app(): Application
	{
		return Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://localhost:8080',
			]]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			httpClient: new FakeHttpClient(),
			signingKey: self::$localKey,
			actorResolver: new InMemoryActorResolver([
				self::CAROL_KEY => new RemoteActor(
					self::CAROL,
					self::CAROL_KEY,
					self::CAROL_INBOX,
					self::$carolKey->publicKeyPem(),
				),
				self::DAN_KEY => new RemoteActor(
					self::DAN,
					self::DAN_KEY,
					self::DAN_INBOX,
					self::$danKey->publicKeyPem(),
				),
			]),
			activityLog: new InMemoryActivityLog(),
			followingRepository: $this->following,
			remotePostRepository: $this->remotePosts,
			blockRepository: new InMemoryBlockRepository(),
			muteRepository: new InMemoryMuteRepository(),
			hiddenDomainRepository: new InMemoryHiddenDomainRepository(),
			reactionRepository: $this->reactions,
			notificationRepository: $this->notifications,
		);
	}

	private function post(): Post
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'Hello from the local instance', 'visibility' => 'public'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $response->status, $response->body);

		return $this->app->posts->get($response->decodedBody()['post']['id']);
	}

	private function noteUrl(string $postId): string
	{
		return 'https://localhost:8080/api/v1/posts/' . rawurlencode($postId);
	}

	private function likeCount(Post $post): int
	{
		return $this->reactions->countsForPosts([$post->id])[$post->id]['likes'];
	}

	private function follow(string $localUserId, string $actorId): void
	{
		$this->following->insert(new FollowedActor(
			'f1',
			$localUserId,
			$actorId,
			self::DAN_INBOX,
			Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	/**
	 * @param array<string, string> $placeholders
	 *
	 * @return array<string, mixed>
	 */
	private function fixture(string $name, array $placeholders = []): array
	{
		$json = (string) file_get_contents(self::FIXTURES . '/' . $name);
		if ($placeholders !== []) {
			$json = str_replace(array_keys($placeholders), array_values($placeholders), $json);
		}

		return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliverCarol(array $activity, ?DateTimeImmutable $at = null): Response
	{
		return $this->deliverAs($activity, self::$carolKey, self::CAROL_KEY, $at);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliverDan(array $activity, ?DateTimeImmutable $at = null): Response
	{
		return $this->deliverAs($activity, self::$danKey, self::DAN_KEY, $at);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliverAs(array $activity, RsaKeyPair $key, string $keyId, ?DateTimeImmutable $at): Response
	{
		$body = json_encode($activity, JSON_THROW_ON_ERROR);
		$headers = HttpSignature::sign(
			$key,
			$keyId,
			'POST',
			'/inbox',
			'localhost',
			$body,
			$at ?? $this->clock->now(),
		);

		return $this->app->handle(new Request(
			method: 'POST',
			path: '/inbox',
			headers: $headers,
			body: $body,
		));
	}
}
