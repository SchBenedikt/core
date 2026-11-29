<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

use function array_column;
use function assert;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The `reply_mode` feed preference against the real kernel.
 *
 * `all` shows every reply, `none` hides them inside the storage queries and
 * `followed` keeps only replies whose author the reader follows — across
 * the local, ActivityPub and AT Protocol graphs. The mode is a display
 * choice: it never widens visibility and anonymous reads are unchanged.
 */
final class FeedReplyModeTest extends TestCase
{
	private const AP_ACTOR = 'https://remote.example/users/dave';

	private const AP_REPLY_ACTOR = 'https://remote.example/users/erin';

	private const AT_ACTOR = 'did:plc:atauthor0000000000000';

	private const AT_FOLLOWED_ACTOR = 'did:plc:atfollowed00000000000';

	private Application $app;

	private MutableClock $clock;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryFollowingRepository $following;

	private InMemoryAtprotoFollowRepository $atprotoFollows;

	protected function setUp(): void
	{
		$this->clock = new MutableClock();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->atprotoFollows = new InMemoryAtprotoFollowRepository();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
			remotePostRepository: $this->remotePosts,
			followingRepository: $this->following,
			atprotoFollowRepository: $this->atprotoFollows,
		);
	}

	public function testReplyModeDefaultsToNoneAndRoundTrips(): void
	{
		$stored = $this->get('alice')->decodedBody()['preference'];
		self::assertSame('none', $stored['reply_mode']);
		self::assertTrue($stored['hide_replies']);

		$response = $this->patch('alice', ['reply_mode' => 'followed']);
		self::assertSame(200, $response->status);
		$stored = $response->decodedBody()['preference'];
		self::assertSame('followed', $stored['reply_mode']);
		// The legacy flag reports that replies are not fully hidden.
		self::assertFalse($stored['hide_replies']);

		$reread = $this->get('alice')->decodedBody()['preference'];
		self::assertSame('followed', $reread['reply_mode']);
		self::assertFalse($reread['hide_replies']);
	}

	public function testAnUnknownReplyModeIsRejected(): void
	{
		$response = $this->patch('alice', ['reply_mode' => 'sideways']);

		self::assertSame(422, $response->status);
		self::assertSame('none', $this->get('alice')->decodedBody()['preference']['reply_mode']);
	}

	public function testTheLegacyHideRepliesWriteMapsOntoTheMode(): void
	{
		$this->patch('alice', ['reply_mode' => 'followed']);
		$this->patch('alice', ['hide_replies' => true]);
		self::assertSame('none', $this->get('alice')->decodedBody()['preference']['reply_mode']);

		$this->patch('alice', ['hide_replies' => false]);
		self::assertSame('all', $this->get('alice')->decodedBody()['preference']['reply_mode']);
	}

	public function testTheModeQueryParameterOverridesTheStoredPreference(): void
	{
		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('carol', 'stranger reply #topic', $rootId);

		$this->patch('alice', ['reply_mode' => 'none']);
		$hidden = $this->timelineContents('alice', '/api/v1/timelines/public');
		self::assertNotContains('stranger reply #topic', $hidden);

		$shown = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/public',
			query: ['reply_mode' => 'all'],
			userId: 'alice',
		));
		self::assertSame(200, $shown->status);
		self::assertContains(
			'stranger reply #topic',
			array_column($shown->decodedBody()['posts'], 'content'),
		);

		$invalid = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/public',
			query: ['reply_mode' => 'everything'],
			userId: 'alice',
		));
		self::assertSame(422, $invalid->status);
	}

	public function testFollowedModeKeepsRepliesFromFollowedAuthorsOnEveryGraph(): void
	{
		$this->follow('alice', 'bob');
		$this->seedRemoteFollow('alice', self::AP_REPLY_ACTOR);
		$this->seedAtprotoFollow('alice', self::AT_FOLLOWED_ACTOR);

		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('bob', 'local reply by followed #topic', $rootId);
		$this->createPost('carol', 'local reply by stranger #topic', $rootId);
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/ap-reply',
			'https://remote.example/notes/ap-reply',
			'ap reply by followed #topic',
			objectAuthorId: self::AP_REPLY_ACTOR,
			inReplyToId: 'https://remote.example/notes/root',
			hashtags: ['topic'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/ap-stranger-reply',
			'https://remote.example/notes/ap-stranger-reply',
			'ap reply by stranger #topic',
			objectAuthorId: self::AP_ACTOR,
			inReplyToId: 'https://remote.example/notes/root',
			hashtags: ['topic'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/at-reply',
			'https://remote.example/notes/at-reply',
			'at reply by followed #topic',
			actorId: self::AT_FOLLOWED_ACTOR,
			objectAuthorId: self::AT_FOLLOWED_ACTOR,
			inReplyToId: 'https://remote.example/notes/root',
			hashtags: ['topic'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/at-stranger-reply',
			'https://remote.example/notes/at-stranger-reply',
			'at reply by stranger #topic',
			actorId: self::AT_ACTOR,
			objectAuthorId: self::AT_ACTOR,
			inReplyToId: 'https://remote.example/notes/root',
			hashtags: ['topic'],
		));

		$this->patch('alice', ['reply_mode' => 'followed']);

		$contents = $this->timelineContents('alice', '/api/v1/timelines/public', ['scope' => 'all']);
		self::assertContains('root #topic', $contents);
		self::assertContains('local reply by followed #topic', $contents);
		self::assertContains('ap reply by followed #topic', $contents);
		self::assertContains('at reply by followed #topic', $contents);
		self::assertNotContains('local reply by stranger #topic', $contents);
		self::assertNotContains('ap reply by stranger #topic', $contents);
		self::assertNotContains('at reply by stranger #topic', $contents);
	}

	public function testFollowedModeAlsoAppliesToTheHashtagTimeline(): void
	{
		$this->follow('alice', 'bob');
		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('bob', 'kept reply #topic', $rootId);
		$this->createPost('carol', 'dropped reply #topic', $rootId);

		$this->patch('alice', ['reply_mode' => 'followed']);

		$contents = $this->timelineContents('alice', '/api/v1/timelines/tag/topic');
		self::assertContains('kept reply #topic', $contents);
		self::assertNotContains('dropped reply #topic', $contents);
	}

	public function testAllModeShowsEveryReplyAgain(): void
	{
		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('carol', 'stranger reply #topic', $rootId);

		$this->patch('alice', ['reply_mode' => 'followed']);
		self::assertNotContains(
			'stranger reply #topic',
			$this->timelineContents('alice', '/api/v1/timelines/public'),
		);

		$this->patch('alice', ['reply_mode' => 'all']);
		self::assertContains(
			'stranger reply #topic',
			$this->timelineContents('alice', '/api/v1/timelines/public'),
		);
	}

	public function testNestedRepliesAndBoostsOfRepliesFollowTheSameRule(): void
	{
		$this->follow('alice', 'bob');
		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$carolReply = $this->createPostId($this->createPost('carol', 'carol reply #topic', $rootId));
		// A nested reply by the followed author inside a stranger's thread.
		$this->createPost('bob', 'nested reply by followed #topic', $carolReply);
		// Bob boosts Carol's reply on the home timeline: the boost carries the
		// reply context, so the followed mode judges it by the reply's author,
		// not by the followed booster.
		$this->boost('bob', $carolReply);

		$this->patch('alice', ['reply_mode' => 'followed']);

		$public = $this->timelineContents('alice', '/api/v1/timelines/public');
		self::assertContains('nested reply by followed #topic', $public);
		self::assertNotContains('carol reply #topic', $public);

		$home = $this->homeContents('alice');
		self::assertContains('nested reply by followed #topic', $home);
		self::assertNotContains('carol reply #topic', $home);

		// `all` restores the boosted reply on the home timeline.
		$this->patch('alice', ['reply_mode' => 'all']);
		self::assertContains('carol reply #topic', $this->homeContents('alice'));
	}

	public function testFollowedModeOnTheHomeTimeline(): void
	{
		$this->follow('alice', 'bob');
		$root = $this->createPost('bob', 'root');
		$rootId = $this->createPostId($root);
		$this->createPost('bob', 'reply by followed', $rootId);

		// Default hides every reply; `followed` restores the ones by bob.
		$this->patch('alice', ['reply_mode' => 'followed']);
		$contents = $this->homeContents('alice');
		self::assertContains('reply by followed', $contents);
	}

	public function testEmptyAndSparsePagesStayConsistent(): void
	{
		$this->patch('alice', ['reply_mode' => 'followed']);

		// Nothing matches the tag: an empty page, not an error.
		$empty = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/tag/nothing',
			userId: 'alice',
		));
		self::assertSame(200, $empty->status);
		self::assertSame([], $empty->decodedBody()['posts']);
		self::assertFalse($empty->decodedBody()['has_more']);

		// A page made only of hidden replies still reports the cursor state
		// of the underlying scan rather than fabricating entries.
		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('carol', 'hidden reply #topic', $rootId);
		$page = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/tag/topic',
			userId: 'alice',
		))->decodedBody();
		self::assertSame(['root #topic'], array_column($page['posts'], 'content'));
	}

	public function testAnonymousReadsIgnoreTheMode(): void
	{
		$root = $this->createPost('carol', 'root #topic');
		$rootId = $this->createPostId($root);
		$this->createPost('carol', 'anonymous reply #topic', $rootId);

		// Anonymous readers have no follow graph: `followed` cannot apply and
		// the historical anonymous behaviour (replies shown) is unchanged.
		$response = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/public',
			query: ['reply_mode' => 'followed'],
		));
		self::assertSame(200, $response->status);
		self::assertContains(
			'anonymous reply #topic',
			array_column($response->decodedBody()['posts'], 'content'),
		);
	}

	/** @return list<string> */
	private function timelineContents(string $userId, string $path, array $query = []): array
	{
		$response = $this->app->handle(new Request('GET', $path, $query, userId: $userId));
		self::assertSame(200, $response->status);

		return array_column($response->decodedBody()['posts'], 'content');
	}

	/** @return list<string> */
	private function homeContents(string $userId): array
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/timelines/home', userId: $userId));
		self::assertSame(200, $response->status);

		return array_column($response->decodedBody()['posts'], 'content');
	}

	private function get(string $userId): Response
	{
		return $this->app->handle(new Request('GET', '/api/v1/feed/preferences', userId: $userId));
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function patch(string $userId, array $body): Response
	{
		return $this->app->handle(new Request(
			'PATCH',
			'/api/v1/feed/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}

	private function follow(string $followerId, string $targetId): void
	{
		$response = $this->app->handle(new Request(
			'POST',
			'/api/v1/accounts/' . rawurlencode($targetId) . '/follow',
			userId: $followerId,
		));
		self::assertSame(200, $response->status);
	}

	private function boost(string $userId, string $postId): void
	{
		$response = $this->app->handle(new Request(
			'POST',
			'/api/v1/posts/' . rawurlencode($postId) . '/boost',
			userId: $userId,
		));
		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
	}

	private function createPost(string $authorId, string $content, ?string $inReplyToId = null): Response
	{
		return $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'in_reply_to_id' => $inReplyToId,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));
	}

	private function createPostId(Response $response): string
	{
		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		$body = $response->decodedBody();
		assert(is_array($body) && is_array($body['post']));

		return (string) $body['post']['id'];
	}

	private function seedRemoteFollow(string $localUserId, string $actorId): void
	{
		$this->following->insert(new FollowedActor(
			id: 'follow-' . $localUserId . '-' . $actorId,
			localUserId: $localUserId,
			actorId: $actorId,
			inboxUrl: 'https://remote.example/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	private function seedAtprotoFollow(string $localUserId, string $subjectDid): void
	{
		$this->atprotoFollows->save(new AtprotoFollow(
			localUserId: $localUserId,
			accountDid: 'did:plc:aliceaccount0000000000',
			subjectDid: $subjectDid,
			rkey: '3jfcg7qmk2f2a',
			uri: 'at://did:plc:aliceaccount0000000000/app.bsky.graph.follow/3jfcg7qmk2f2a',
			cid: 'bafkrei7qmk2f2a0000000000000000000000000000000000000000000',
			state: AtprotoFollow::ACTIVE,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	private function remotePost(
		string $activityId,
		string $objectId,
		string $content,
		string $actorId = self::AP_ACTOR,
		?string $objectAuthorId = null,
		?string $inReplyToId = null,
		array $hashtags = [],
	): RemotePost {
		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: $content,
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $objectAuthorId,
			inReplyToId: $inReplyToId,
			audience: Visibility::Public,
			hashtags: $hashtags,
		);
	}
}
