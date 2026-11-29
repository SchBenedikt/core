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
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

use function array_column;
use function assert;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The `sources` and `languages` feed preferences against the real kernel.
 *
 * Sources split rows on the storage boundary the timelines actually carry —
 * `local` posts versus stored federated rows — while languages match on the
 * primary subtag of the language proven at ingest. Both are display choices:
 * they run after visibility, block and moderation rules and never widen what
 * a reader may see. A versioned cursor keeps a mid-pagination preference
 * change from silently mixing two filter generations.
 */
final class FeedSourceLanguageFiltersTest extends TestCase
{
	private const AP_ACTOR = 'https://remote.example/users/dave';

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

	public function testSourcesAndLanguagesRoundTripThroughThePreferencesRoute(): void
	{
		$stored = $this->get('alice')->decodedBody()['preference'];
		self::assertSame(['local', 'remote'], $stored['sources']);
		self::assertSame([], $stored['languages']);

		$response = $this->patch('alice', ['sources' => ['remote'], 'languages' => ['en', 'pt-BR']]);
		self::assertSame(200, $response->status);
		$stored = $response->decodedBody()['preference'];
		self::assertSame(['remote'], $stored['sources']);
		self::assertSame(['en', 'pt-br'], $stored['languages']);

		$reread = $this->get('alice')->decodedBody()['preference'];
		self::assertSame(['remote'], $reread['sources']);
		self::assertSame(['en', 'pt-br'], $reread['languages']);
	}

	public function testInvalidSourcesAndLanguagesAreRejected(): void
	{
		self::assertSame(422, $this->patch('alice', ['sources' => ['atproto']])->status);
		self::assertSame(422, $this->patch('alice', ['sources' => []])->status);
		self::assertSame(422, $this->patch('alice', ['languages' => ['not a tag!']])->status);

		// A rejected write changes nothing.
		$stored = $this->get('alice')->decodedBody()['preference'];
		self::assertSame(['local', 'remote'], $stored['sources']);
		self::assertSame([], $stored['languages']);
	}

	public function testTheStoredSourceFilterSplitsLocalAndRemoteRows(): void
	{
		$this->createPost('carol', 'local post #topic');
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/remote-1',
			'https://remote.example/notes/remote-1',
			'remote post #topic',
			hashtags: ['topic'],
		));

		$all = $this->timelineContents('alice', '/api/v1/timelines/tag/topic', ['scope' => 'all']);
		self::assertContains('local post #topic', $all);
		self::assertContains('remote post #topic', $all);

		$this->patch('alice', ['sources' => ['remote']]);
		$remoteOnly = $this->timelineContents('alice', '/api/v1/timelines/tag/topic', ['scope' => 'all']);
		self::assertNotContains('local post #topic', $remoteOnly);
		self::assertContains('remote post #topic', $remoteOnly);

		$this->patch('alice', ['sources' => ['local']]);
		$localOnly = $this->timelineContents('alice', '/api/v1/timelines/tag/topic', ['scope' => 'all']);
		self::assertContains('local post #topic', $localOnly);
		self::assertNotContains('remote post #topic', $localOnly);
	}

	public function testTheSourcesQueryParameterOverridesTheStoredPreference(): void
	{
		$this->createPost('carol', 'local post #topic');
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/remote-1',
			'https://remote.example/notes/remote-1',
			'remote post #topic',
			hashtags: ['topic'],
		));

		$this->patch('alice', ['sources' => ['remote']]);
		$override = $this->timelineContents(
			'alice',
			'/api/v1/timelines/tag/topic',
			['scope' => 'all', 'sources' => 'local'],
		);
		self::assertContains('local post #topic', $override);
		self::assertNotContains('remote post #topic', $override);

		$invalid = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/tag/topic',
			query: ['sources' => 'atproto'],
			userId: 'alice',
		));
		self::assertSame(422, $invalid->status);
	}

	public function testTheStoredLanguageFilterMatchesPrimarySubtags(): void
	{
		$this->createPost('carol', 'english post #topic', language: 'en');
		$this->createPost('carol', 'german post #topic', language: 'de');
		$this->createPost('carol', 'unlabelled post #topic');
		$this->remotePosts->insert($this->remotePost(
			activityId: 'https://remote.example/activities/remote-en',
			objectId: 'https://remote.example/notes/remote-en',
			content: 'remote english post #topic',
			hashtags: ['topic'],
			metadata: new RemoteObjectMetadata(language: 'en-US'),
		));
		$this->remotePosts->insert($this->remotePost(
			activityId: 'https://remote.example/activities/remote-de',
			objectId: 'https://remote.example/notes/remote-de',
			content: 'remote german post #topic',
			hashtags: ['topic'],
			metadata: new RemoteObjectMetadata(language: 'de'),
		));

		$this->patch('alice', ['languages' => ['en']]);

		$contents = $this->timelineContents('alice', '/api/v1/timelines/tag/topic', ['scope' => 'all']);
		self::assertContains('english post #topic', $contents);
		self::assertContains('remote english post #topic', $contents);
		self::assertNotContains('german post #topic', $contents);
		self::assertNotContains('unlabelled post #topic', $contents);
		self::assertNotContains('remote german post #topic', $contents);

		// The query parameter overrides the stored list.
		$override = $this->timelineContents(
			'alice',
			'/api/v1/timelines/tag/topic',
			['scope' => 'all', 'lang' => 'de'],
		);
		self::assertContains('german post #topic', $override);
		self::assertContains('remote german post #topic', $override);
		self::assertNotContains('english post #topic', $override);
	}

	public function testFiltersApplyToTheHomeTimeline(): void
	{
		$this->follow('alice', 'bob');
		$this->seedRemoteFollow('alice', self::AP_ACTOR);
		$this->createPost('bob', 'local followed post', language: 'en');
		$this->remotePosts->insert($this->remotePost(
			'https://remote.example/activities/home-remote',
			'https://remote.example/notes/home-remote',
			'remote followed post',
			metadata: new RemoteObjectMetadata(language: 'de'),
		));

		$all = $this->homeContents('alice');
		self::assertContains('local followed post', $all);
		self::assertContains('remote followed post', $all);

		$this->patch('alice', ['sources' => ['remote']]);
		$remoteOnly = $this->homeContents('alice');
		self::assertNotContains('local followed post', $remoteOnly);
		self::assertContains('remote followed post', $remoteOnly);

		$this->patch('alice', ['sources' => ['local', 'remote'], 'languages' => ['en']]);
		$english = $this->homeContents('alice');
		self::assertContains('local followed post', $english);
		self::assertNotContains('remote followed post', $english);
	}

	public function testACursorFromAnotherFilterGenerationResetsThePage(): void
	{
		$this->createPost('carol', 'first post', language: 'en');
		$this->createPost('carol', 'second post', language: 'en');
		$this->createPost('carol', 'third post', language: 'en');

		$page = $this->timelinePage('alice', '/api/v1/timelines/public', ['limit' => '1']);
		self::assertTrue($page['has_more']);
		self::assertStringStartsWith('fv1.', (string) $page['next_before_id']);
		$firstId = $page['posts'][0]['id'];

		// Continuing under the same filters walks forward.
		$next = $this->timelinePage('alice', '/api/v1/timelines/public', [
			'limit' => '1',
			'before' => (string) $page['next_before'],
			'before_id' => (string) $page['next_before_id'],
		]);
		self::assertNotSame($firstId, $next['posts'][0]['id']);

		// A stored-preference change makes the old cursor a different filter
		// generation: the reader restarts at the first page rather than
		// silently mixing generations. English still matches every post, so
		// the reset is observable as the first row again.
		$this->patch('alice', ['languages' => ['en']]);
		$reset = $this->timelinePage('alice', '/api/v1/timelines/public', [
			'limit' => '1',
			'before' => (string) $page['next_before'],
			'before_id' => (string) $page['next_before_id'],
		]);
		self::assertSame($firstId, $reset['posts'][0]['id']);

		// A source selection that hides every row empties the page without
		// letting the stale cursor smuggle rows through.
		$this->patch('alice', ['languages' => [], 'sources' => ['remote']]);
		$empty = $this->timelinePage('alice', '/api/v1/timelines/public', [
			'limit' => '1',
			'before' => (string) $page['next_before'],
			'before_id' => (string) $page['next_before_id'],
		]);
		self::assertSame([], $empty['posts']);
	}

	public function testLegacyUnversionedCursorsStillPage(): void
	{
		$this->createPost('carol', 'first post');
		$this->createPost('carol', 'second post');

		$page = $this->timelinePage('alice', '/api/v1/timelines/public', ['limit' => '1']);
		$rawId = $page['posts'][0]['id'];

		// A cursor minted before versioning (or by hand) carries no tag and
		// keeps the historical pass-through behaviour.
		$next = $this->timelinePage('alice', '/api/v1/timelines/public', [
			'limit' => '1',
			'before' => (string) $page['next_before'],
			'before_id' => $rawId,
		]);
		self::assertNotSame($rawId, $next['posts'][0]['id']);
	}

	public function testTheMastodonSurfaceHonoursTheStoredFilters(): void
	{
		$app = $this->mastodonApp();
		$this->createPost('carol', 'local english #topic', language: 'en', app: $app);
		$this->createPost('carol', 'local german #topic', language: 'de', app: $app);

		$all = $this->mastodonTimeline($app, '/timelines/public');
		self::assertCount(2, $all);

		// The native preferences route writes the same store the
		// compatibility surface reads.
		$app->handle(new Request(
			'PATCH',
			'/api/v1/feed/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['languages' => ['en']], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		$filtered = $this->mastodonTimeline($app, '/timelines/public');
		self::assertCount(1, $filtered);
		self::assertStringContainsString('english', (string) ($filtered[0]['content'] ?? ''));

		$app->handle(new Request(
			'PATCH',
			'/api/v1/feed/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['languages' => [], 'sources' => ['remote']], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		// The Mastodon public timeline only ever serves local rows, so a
		// remote-only source selection empties it.
		self::assertSame([], $this->mastodonTimeline($app, '/timelines/public'));
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function createPost(string $authorId, string $content, ?string $inReplyToId = null, ?string $language = null, ?Application $app = null): Response
	{
		return ($app ?? $this->app)->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'in_reply_to_id' => $inReplyToId,
				'language' => $language,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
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

	private function remotePost(
		string $activityId,
		string $objectId,
		string $content,
		string $actorId = self::AP_ACTOR,
		?string $objectAuthorId = null,
		?string $inReplyToId = null,
		array $hashtags = [],
		?RemoteObjectMetadata $metadata = null,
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
			metadata: $metadata,
		);
	}

	/**
	 * @return list<string>
	 */
	private function timelineContents(string $userId, string $path, array $query = []): array
	{
		$response = $this->app->handle(new Request('GET', $path, $query, userId: $userId));
		self::assertSame(200, $response->status);

		return array_column($response->decodedBody()['posts'], 'content');
	}

	/**
	 * @return list<string>
	 */
	private function homeContents(string $userId): array
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/timelines/home', userId: $userId));
		self::assertSame(200, $response->status);

		return array_column($response->decodedBody()['posts'], 'content');
	}

	/**
	 * @param array<string, mixed> $query
	 *
	 * @return array<string, mixed>
	 */
	private function timelinePage(string $userId, string $path, array $query): array
	{
		$response = $this->app->handle(new Request('GET', $path, $query, userId: $userId));
		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		assert(is_array($body));

		return $body;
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

	private function mastodonApp(): Application
	{
		return Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
					'mastodon.prefix' => MastodonApiConfig::DEFAULT_PREFIX,
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function mastodonTimeline(Application $app, string $path): array
	{
		$response = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . $path,
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		assert(is_array($body));

		return $body;
	}
}
