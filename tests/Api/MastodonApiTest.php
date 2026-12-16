<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteEventMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteMediaMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePlaceMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePoll;
use AlohaSocial\Core\Domain\Federation\RemotePollOption;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationRecordStatus;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Post\BatchBoostLookup;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use DateTimeImmutable;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryBookmarkRepository;
use AlohaSocial\Core\Domain\Post\InMemoryBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Search\RemoteActorProfile;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Domain\Search\RemoteSearchException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\FollowActor;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\CountingBatchProfileProvider;
use AlohaSocial\Core\Tests\Support\CountingFavouriteRepository;
use AlohaSocial\Core\Tests\Support\FailingNotificationRepository;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefill;
use function imagepng;
use function ob_get_clean;
use function ob_start;
use function substr;

/**
 * End-to-end coverage for the optional Mastodon compatibility surface.
 *
 * The routes are additive and disabled by default; this test exercises the
 * real HTTP kernel, the shared post service, scopes, form/JSON input,
 * idempotency keys and the id-aware cursor.
 */
final class MastodonApiTest extends TestCase
{
	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testInstanceIsServedUnderTheDefaultPrefix(): void
	{
		$response = $this->app()->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/instance'));

		self::assertSame(200, $response->status);
		self::assertSame('Aloha Social', $response->decodedBody()['title']);
		self::assertSame('4.2.0 (compatible; Aloha Social 0.1.0)', $response->decodedBody()['version']);
		self::assertSame([
			'max_options' => 4,
			'max_characters_per_option' => 50,
			'min_expiration' => 300,
			'max_expiration' => 604800,
		], $response->decodedBody()['configuration']['polls']);
	}

	public function testInstanceExposesConfiguredMetadataAndLocalStats(): void
	{
		$app = $this->app(actors: ['alice', 'bob'], instanceConfig: [
			'instance.description' => 'A small test instance.',
			'instance.contact_email' => 'admin@social.example',
			'instance.contact_account' => 'alice',
			'instance.registrations' => 'true',
			'instance.approval_required' => 'false',
			'instance.invites_enabled' => 'true',
			'instance.languages' => 'de, en',
			'instance.thumbnail' => 'https://social.example/thumbnail.png',
		]);
		$this->createStatus($app, ['status' => 'first local status']);
		$this->createStatus($app, ['status' => 'second local status'], userId: 'bob');

		$response = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/instance'));
		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertSame('A small test instance.', $body['short_description']);
		self::assertSame('A small test instance.', $body['description']);
		self::assertSame('admin@social.example', $body['email']);
		self::assertTrue($body['registrations']);
		self::assertFalse($body['approval_required']);
		self::assertTrue($body['invites_enabled']);
		self::assertSame(['de', 'en'], $body['languages']);
		self::assertSame('https://social.example/thumbnail.png', $body['thumbnail']);
		self::assertSame('alice', $body['contact_account']['id']);
		self::assertSame([
			'user_count' => 2,
			'status_count' => 2,
			'domain_count' => 0,
		], $body['stats']);

		// The core endpoint shares the same description and the additive stats.
		$core = $app->handle(new Request('GET', '/api/v1/instance'));
		self::assertSame(200, $core->status);
		self::assertSame('A small test instance.', $core->decodedBody()['instance']['description']);
		self::assertSame(2, $core->decodedBody()['instance']['stats']['status_count']);
	}

	public function testInstanceContactAccountIsOmittedWhenItIsNotLocal(): void
	{
		$response = $this->app(instanceConfig: ['instance.contact_account' => 'ghost'])->handle(
			new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/instance'),
		);

		self::assertSame(200, $response->status);
		self::assertNull($response->decodedBody()['contact_account']);
	}

	public function testAuthenticatedHomeTimelineReturnsLocalAndAcceptedRemoteStatusesWithCursor(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remoteId = 'https://remote.example/activities/home-1';
		$remoteObjectId = 'https://remote.example/notes/home-1';
		$remotePosts->insert(new RemotePost(
			activityId: $remoteId,
			objectId: $remoteObjectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'Followed remote update',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+1 second'),
			objectAuthorId: $actorId,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);
		$local = $this->createStatus($app, ['status' => 'My local update'])->decodedBody();

		$first = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			query: ['limit' => '1'],
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $first->status);
		self::assertSame($remoteObjectId, $first->decodedBody()[0]['id']);
		self::assertSame($actorId, $first->decodedBody()[0]['account']['id']);
		self::assertStringContainsString(rawurlencode($remoteObjectId), $first->headers['Link']);

		$next = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			query: ['limit' => '1', 'max_id' => $remoteObjectId],
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $next->status);
		self::assertSame($local['id'], $next->decodedBody()[0]['id']);

		$newer = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			query: ['limit' => '1', 'since_id' => $local['id']],
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $newer->status);
		self::assertSame($remoteObjectId, $newer->decodedBody()[0]['id']);

		$afterMin = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			query: ['limit' => '1', 'min_id' => $local['id']],
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $afterMin->status, json_encode($afterMin->decodedBody()));
		self::assertSame($remoteObjectId, $afterMin->decodedBody()[0]['id']);

		self::assertSame(401, $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
		))->status);
		self::assertSame(403, $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['write:statuses'],
		))->status);
	}

	public function testHomePublicAndHashtagTimelinesHonorStoredFeedPreferences(): void
	{
		$carolId = 'https://remote.example/users/carol';
		$following = new InMemoryFollowingRepository();
		foreach (['bob', 'carol'] as $name) {
			$following->insert(new FollowedActor(
				id: 'follow-alice-' . $name,
				localUserId: 'alice',
				actorId: 'https://remote.example/users/' . $name,
				inboxUrl: 'https://remote.example/users/' . $name . '/inbox',
				followedAt: $this->clock->now(),
				state: FollowState::Accepted,
			));
		}
		$remotePosts = new InMemoryRemotePostRepository();
		// Dave's objects exist so the boosts can be projected, but Dave is not
		// followed, so the objects themselves never enter Alice's feed.
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/dave-reply',
			objectId: 'https://remote.example/notes/dave-reply',
			actorId: 'https://remote.example/users/dave',
			kind: RemotePostKind::Post,
			content: 'dave reply',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('-2 seconds'),
			objectAuthorId: 'https://remote.example/users/dave',
			inReplyToId: 'https://remote.example/notes/dave-root',
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/dave-plain',
			objectId: 'https://remote.example/notes/dave-plain',
			actorId: 'https://remote.example/users/dave',
			kind: RemotePostKind::Post,
			content: 'dave plain',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('-1 second'),
			objectAuthorId: 'https://remote.example/users/dave',
		));
		// Carol boosts two of Dave's objects. Dave is not followed, so each
		// boost is the only representation of its object in Alice's feed.
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/boost-reply',
			objectId: 'https://remote.example/notes/dave-reply',
			actorId: $carolId,
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+2 seconds'),
			objectAuthorId: 'https://remote.example/users/dave',
			inReplyToId: 'https://remote.example/notes/dave-root',
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/boost-plain',
			objectId: 'https://remote.example/notes/dave-plain',
			actorId: $carolId,
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+1 second'),
			objectAuthorId: 'https://remote.example/users/dave',
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/bob-post',
			objectId: 'https://remote.example/notes/bob-post',
			actorId: 'https://remote.example/users/bob',
			kind: RemotePostKind::Post,
			content: 'bob #pref root',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: 'https://remote.example/users/bob',
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$homeIds = static function () use ($app): array {
			$response = $app->handle(new Request(
				method: 'GET',
				path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
				userId: 'alice',
				scopes: ['read:statuses'],
			));
			self::assertSame(200, $response->status);

			return array_column($response->decodedBody(), 'id');
		};

		// Without a stored preference the compatibility surface keeps its
		// historical behaviour: replies and boosts all render.
		self::assertContains('https://remote.example/activities/boost-reply', $homeIds());
		self::assertContains('https://remote.example/activities/boost-plain', $homeIds());

		// hide_replies removes the boost of a reply even though the reply
		// itself is not in the feed: the boost carries the reply marker.
		$this->patchFeedPreference($app, ['hide_replies' => true]);
		self::assertNotContains('https://remote.example/activities/boost-reply', $homeIds());
		self::assertContains('https://remote.example/activities/boost-plain', $homeIds());

		// hide_boosts removes every boost entry; the plain remote post stays.
		$this->patchFeedPreference($app, ['hide_replies' => false, 'hide_boosts' => true]);
		$ids = $homeIds();
		self::assertNotContains('https://remote.example/activities/boost-reply', $ids);
		self::assertNotContains('https://remote.example/activities/boost-plain', $ids);
		self::assertContains('https://remote.example/notes/bob-post', $ids);

		// The same stored preference steers the public and hashtag timelines:
		// a local reply tagged #pref disappears when replies are hidden.
		$this->patchFeedPreference($app, ['hide_replies' => true, 'hide_boosts' => false]);
		$root = $this->createStatus($app, ['status' => 'tagged #pref root'])->decodedBody();
		$reply = $this->createStatus($app, [
			'status' => 'tagged #pref reply',
			'in_reply_to_id' => $root['id'],
		])->decodedBody();

		$publicIds = static function () use ($app): array {
			$response = $app->handle(new Request(
				method: 'GET',
				path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
				userId: 'alice',
				scopes: ['read:statuses'],
			));
			self::assertSame(200, $response->status);

			return array_column($response->decodedBody(), 'id');
		};
		$tagIds = static function () use ($app): array {
			$response = $app->handle(new Request(
				method: 'GET',
				path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/tag/pref',
				userId: 'alice',
				scopes: ['read:statuses'],
			));
			self::assertSame(200, $response->status);

			return array_column($response->decodedBody(), 'id');
		};

		self::assertNotContains($reply['id'], $publicIds());
		self::assertNotContains($reply['id'], $tagIds());
		self::assertContains($root['id'], $publicIds());
		self::assertContains($root['id'], $tagIds());

		$this->patchFeedPreference($app, ['hide_replies' => false]);
		self::assertContains($reply['id'], $publicIds());
		self::assertContains($reply['id'], $tagIds());
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	private function patchFeedPreference(Application $app, array $changes): void
	{
		$response = $app->handle(new Request(
			method: 'PATCH',
			path: '/api/v1/feed/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($changes, JSON_THROW_ON_ERROR),
			userId: 'alice',
			scopes: ['read', 'write'],
		));
		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
	}

	public function testRemoteStatusCountsStoredRemoteAnnouncesAsObservedBoosts(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$objectId = 'https://remote.example/notes/counts-1';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/counts-1',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'A remote post with observed engagement',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		// Two remote actors announced the object; one announce was later
		// deleted and must not be counted.
		foreach (['carol', 'dave'] as $announcer) {
			$remotePosts->insert(new RemotePost(
				activityId: 'https://remote.example/activities/announce-' . $announcer,
				objectId: $objectId,
				actorId: 'https://' . $announcer . '.example/users/' . $announcer,
				kind: RemotePostKind::Boost,
				content: '',
				contentWarning: null,
				publishedAt: $this->clock->now(),
			));
		}
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/announce-erin',
			objectId: $objectId,
			actorId: 'https://erin.example/users/erin',
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: $this->clock->now(),
		));
		$remotePosts->softDeleteByActivityId(
			'https://remote.example/activities/announce-erin',
			'https://erin.example/users/erin',
			$this->clock->now(),
		);
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);
		$this->showCounts($app, 'alice');

		$shown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($objectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $shown->status);
		self::assertSame(2, $shown->decodedBody()['reblogs_count']);
		self::assertFalse($shown->decodedBody()['reblogged']);

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $timeline->status);
		self::assertSame($objectId, $timeline->decodedBody()[0]['id']);
		self::assertSame(2, $timeline->decodedBody()[0]['reblogs_count']);
	}

	public function testStatusesProjectHashtagsDerivedFromTheirContent(): void
	{
		$app = $this->app(actors: ['alice']);
		$local = $this->createStatus($app, ['status' => 'shipping #devops notes'])->decodedBody();

		$shown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $local['id'],
		));
		self::assertSame(200, $shown->status);
		self::assertSame(
			[['name' => 'devops', 'url' => 'https://social.example/api/v1/timelines/tag/devops']],
			$shown->decodedBody()['tags'],
		);

		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/tagged-1',
			objectId: 'https://remote.example/notes/tagged-1',
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'remote #fediverse post',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		$remoteApp = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$timeline = $remoteApp->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $timeline->status);
		self::assertSame(
			[['name' => 'fediverse', 'url' => 'https://social.example/api/v1/timelines/tag/fediverse']],
			$timeline->decodedBody()[0]['tags'],
		);
	}

	public function testARemoteStatusProjectsItsAudienceAndImportedMedia(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remoteId = 'https://remote.example/activities/media-1';
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: $remoteId,
			objectId: 'https://remote.example/notes/media-1',
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'A remote picture',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			audience: Visibility::Followers,
		));
		$remotePosts->linkAttachments($remoteId, ['remote-att-1']);
		$attachments = new InMemoryAttachmentRepository();
		$attachments->insert(new Attachment(
			id: 'remote-att-1',
			ownerId: $actorId,
			storageKey: 'media/remote-att-1/original.png',
			thumbnailKey: 'media/remote-att-1/thumbnail.png',
			mimeType: 'image/png',
			width: 10,
			height: 10,
			byteSize: 100,
			altText: 'Remote alt text',
			createdAt: $this->clock->now(),
			sourceUrl: 'https://media.remote.example/pic.png',
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
			attachments: $attachments,
			blobs: new InMemoryBlobStore(),
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status);
		$status = $response->decodedBody()[0];
		// The stored audience is projected; the placeholder always said public.
		self::assertSame('private', $status['visibility']);
		self::assertCount(1, $status['media_attachments']);
		self::assertSame('Remote alt text', $status['media_attachments'][0]['description']);
		self::assertSame('image', $status['media_attachments'][0]['type']);
	}

	public function testARemoteReplyToALocalPostNamesTheParentAccount(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(
			actors: ['alice', 'bob'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);
		$parent = $this->createStatus($app, ['status' => 'local parent'], userId: 'bob')->decodedBody();

		$objectId = 'https://remote.example/notes/reply-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/reply-1',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'a remote reply',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			inReplyToId: 'https://social.example/api/v1/posts/' . $parent['id'],
		));

		// The signed-in home feed hides remote replies, so read the status
		// directly — the same projection the timeline would use.
		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($objectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame('bob', $response->decodedBody()['in_reply_to_account_id']);
	}

	public function testARemoteReplyToARemoteParentNamesTheParentAuthor(): void
	{
		$authorId = 'https://remote.example/users/bob';
		$parentAuthorId = 'https://remote.example/users/carol';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $authorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$parentObjectId = 'https://remote.example/notes/parent-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/parent-1',
			objectId: $parentObjectId,
			actorId: $parentAuthorId,
			kind: RemotePostKind::Post,
			content: 'the remote parent',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $parentAuthorId,
			audience: Visibility::Public,
		));
		$replyObjectId = 'https://remote.example/notes/reply-remote-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/reply-remote-1',
			objectId: $replyObjectId,
			actorId: $authorId,
			kind: RemotePostKind::Post,
			content: 'the remote reply',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+1 second'),
			objectAuthorId: $authorId,
			inReplyToId: $parentObjectId,
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($replyObjectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame($parentObjectId, $response->decodedBody()['in_reply_to_id']);
		self::assertSame($parentAuthorId, $response->decodedBody()['in_reply_to_account_id']);
	}

	public function testARemoteReplyHidesAParentTheViewerMayNotRead(): void
	{
		$authorId = 'https://remote.example/users/bob';
		$parentAuthorId = 'https://remote.example/users/carol';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $authorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$parentObjectId = 'https://remote.example/notes/followers-only-parent';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/followers-only-parent',
			objectId: $parentObjectId,
			actorId: $parentAuthorId,
			kind: RemotePostKind::Post,
			content: 'a followers-only parent',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $parentAuthorId,
			audience: Visibility::Followers,
		));
		$replyObjectId = 'https://remote.example/notes/public-reply';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/public-reply',
			objectId: $replyObjectId,
			actorId: $authorId,
			kind: RemotePostKind::Post,
			content: 'a public reply',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+1 second'),
			objectAuthorId: $authorId,
			inReplyToId: $parentObjectId,
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($replyObjectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		// Alice does not follow the parent author, so the parent account id
		// stays hidden exactly like the parent status itself would be.
		self::assertNull($response->decodedBody()['in_reply_to_account_id']);
	}

	public function testARemoteStatusProjectsMentionMarkupFromItsStoredContent(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$objectId = 'https://remote.example/notes/mentions-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/mentions-1',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: '<p>hi <a href="https://remote.example/@carol" class="u-url mention" rel="mention">@<span>carol</span></a>'
				. ' and <a href="https://social.example/@bob" class="mention">@bob</a>'
				. ' plus <a href="https://remote.example/notes/plain-link">a plain link</a></p>',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice', 'bob'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($objectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$mentions = $response->decodedBody()['mentions'];
		self::assertCount(2, $mentions);
		self::assertSame('https://remote.example/@carol', $mentions[0]['id']);
		self::assertSame('carol@remote.example', $mentions[0]['acct']);
		// A mention of a local account resolves through the local directory.
		self::assertSame('bob', $mentions[1]['id']);
		self::assertSame('bob', $mentions[1]['acct']);

		// The home timeline projects the same status through the batched
		// remote hydration path.
		$timeline = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $timeline->status, (string) json_encode($timeline->decodedBody()));
		self::assertSame($mentions, $timeline->decodedBody()[0]['mentions']);
	}

	public function testARemoteEventStatusProjectsItsStoredParticipationCard(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$objectId = 'https://remote.example/events/meetup-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/meetup-1',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			objectType: RemoteObjectType::Event,
			metadata: new RemoteObjectMetadata(
				title: 'Community meetup',
				event: new RemoteEventMetadata(
					name: 'Community meetup',
					startsAt: $this->clock->now(),
					location: 'Town hall',
					place: new RemotePlaceMetadata(
						name: 'Town hall',
						address: '1 Main St',
					),
					participationUrl: 'https://events.example/e/meetup-1',
				),
			),
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($objectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$card = $response->decodedBody()['card'];
		self::assertIsArray($card);
		self::assertSame('link', $card['type']);
		self::assertSame('https://events.example/e/meetup-1', $card['url']);
		self::assertSame('Community meetup', $card['title']);
		// The card description carries only the place the peer published.
		self::assertSame('Town hall, 1 Main St', $card['description']);
	}

	public function testARemoteNoteWithoutAStoredLinkKeepsACardlessProjection(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$objectId = 'https://remote.example/notes/no-card';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/no-card',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'plain text',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($objectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status);
		self::assertNull($response->decodedBody()['card']);
		self::assertSame([], $response->decodedBody()['mentions']);
		self::assertSame([], $response->decodedBody()['emojis']);
	}

	public function testARemoteStatusProjectsStoredEmojiLanguageAndMediaSources(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$objectId = 'https://remote.example/videos/clip-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/clip-1',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			objectType: RemoteObjectType::Video,
			metadata: new RemoteObjectMetadata(
				language: 'en',
				emojis: [
					['shortcode' => 'peertube', 'url' => 'https://cdn.example/peertube.png'],
				],
				media: new RemoteMediaMetadata(
					durationSeconds: 90,
					thumbnailUrl: 'https://cdn.example/thumb.jpg',
					sources: [
						'video/mp4' => 'https://cdn.example/clip.mp4',
						'video/webm' => 'https://cdn.example/clip.webm',
					],
				),
			),
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$response = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($objectId),
			userId: 'alice',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$status = $response->decodedBody();
		self::assertSame('en', $status['language']);
		self::assertSame([
			[
				'category' => null,
				'shortcode' => 'peertube',
				'static_url' => 'https://cdn.example/peertube.png',
				'url' => 'https://cdn.example/peertube.png',
				'visible_in_picker' => true,
			],
		], $status['emojis']);
		self::assertCount(1, $status['media_attachments']);
		$attachment = $status['media_attachments'][0];
		self::assertSame('video', $attachment['type']);
		self::assertSame('https://cdn.example/clip.mp4', $attachment['url']);
		self::assertSame('https://cdn.example/thumb.jpg', $attachment['preview_url']);
		self::assertSame($objectId, $attachment['remote_url']);
		self::assertSame(90, $attachment['meta']['original']['duration']);
	}

	public function testALocalStatusCountsStoredRemoteAnnouncesAsBoosts(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(actors: ['alice'], remotePostRepository: $remotePosts);
		$local = $this->createStatus($app, ['status' => 'boost me'])->decodedBody();

		// A remote actor's Announce of our post is stored under the post's
		// canonical object id; it is a real boost the count must include.
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/announce-1',
			objectId: 'https://social.example/api/v1/posts/' . $local['id'],
			actorId: 'https://remote.example/users/carol',
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			audience: Visibility::Public,
		));

		$single = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $local['id'],
		));
		self::assertSame(200, $single->status);
		self::assertSame(1, $single->decodedBody()['reblogs_count']);

		$batch = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/statuses',
		));
		self::assertSame(200, $batch->status);
		$statuses = array_values(array_filter(
			$batch->decodedBody(),
			static fn (array $status): bool => $status['id'] === $local['id'],
		));
		self::assertCount(1, $statuses);
		self::assertSame(1, $statuses[0]['reblogs_count']);
	}

	public function testARemoteStatusReportsTheViewersMuteOfItsAuthor(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$objectId = 'https://remote.example/notes/muted-1';
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/muted-1',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'from a muted author',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);
		$encodedId = rawurlencode($objectId);

		$before = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $encodedId,
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $before->status, (string) json_encode($before->decodedBody()));
		self::assertFalse($before->decodedBody()['muted']);

		$mute = $this->muteAccount($app, $actorId);
		self::assertSame(200, $mute->status, (string) json_encode($mute->decodedBody()));

		$after = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $encodedId,
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $after->status);
		self::assertTrue($after->decodedBody()['muted']);
	}

	public function testTheSurfaceIsDisabledByDefaultAndWithTheFlagOff(): void
	{
		$app = $this->app(enabled: false);
		$response = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/instance',
		));

		self::assertSame(404, $response->status);
		self::assertSame('mastodon_api_disabled', $response->decodedBody()['error']['code']);

		// The gate runs before auth and scopes: a hidden feature must not
		// reveal a different error to a caller with a token.
		$write = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses',
			body: 'status=no',
			userId: 'alice',
			scopes: ['write:statuses'],
		));
		self::assertSame(404, $write->status);
		self::assertSame('mastodon_api_disabled', $write->decodedBody()['error']['code']);
	}

	public function testCreateReadAndDeleteAStatus(): void
	{
		$app = $this->app();
		$created = $this->createStatus($app, [
			'status' => 'hello <world>',
			'spoiler_text' => 'spoilers',
		]);

		self::assertSame(200, $created->status);
		$status = $created->decodedBody();
		self::assertSame('public', $status['visibility']);
		self::assertTrue($status['sensitive']);
		self::assertSame('spoilers', $status['spoiler_text']);
		self::assertSame('<p>hello &lt;world&gt;</p>', $status['content']);
		self::assertSame('alice', $status['account']['acct']);
		self::assertSame('https://social.example/@alice', $status['account']['url']);

		$shown = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id']));
		self::assertSame(200, $shown->status);
		self::assertSame($status['id'], $shown->decodedBody()['id']);

		$account = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/statuses',
		));
		self::assertSame(200, $account->status);
		self::assertCount(1, $account->decodedBody());
		self::assertSame($status['id'], $account->decodedBody()[0]['id']);

		$deleted = $app->handle(new Request(
			method: 'DELETE',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'alice',
			scopes: ['write:statuses'],
		));
		self::assertSame(204, $deleted->status);

		$missing = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
		));
		self::assertSame(404, $missing->status);
	}

	public function testScopesAreEnforcedAndAParentScopeGrantsItsChildren(): void
	{
		$app = $this->app();

		$anonymous = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses',
			body: 'status=no-auth',
		));
		self::assertSame(401, $anonymous->status);

		$noScope = $this->createStatus($app, ['status' => 'no scope'], scopes: ['read:statuses']);
		self::assertSame(403, $noScope->status);
		self::assertSame('insufficient_scope', $noScope->decodedBody()['error']['code']);

		$withParent = $this->createStatus($app, ['status' => 'parent scope'], scopes: ['write']);
		self::assertSame(200, $withParent->status);

		$verifyWithoutScope = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/verify_credentials',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(403, $verifyWithoutScope->status);

		$verify = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/verify_credentials',
			userId: 'alice',
			scopes: ['read:accounts'],
		));
		self::assertSame(200, $verify->status);
		self::assertSame('alice', $verify->decodedBody()['id']);
	}

	public function testCreateStatusWithPollReturnsAndReadsTheMastodonPoll(): void
	{
		$app = $this->app();
		$created = $this->createStatus($app, [
			'status' => 'Which option?',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
				'multiple' => 'true',
				'hide_totals' => 'true',
			],
		]);

		self::assertSame(200, $created->status);
		$status = $created->decodedBody();
		$poll = $status['poll'];
		self::assertSame('poll-' . $status['id'], $poll['id']);
		self::assertSame('2026-11-11T11:00:00.000Z', $poll['expires_at']);
		self::assertFalse($poll['expired']);
		self::assertTrue($poll['multiple']);
		self::assertSame(0, $poll['votes_count']);
		self::assertSame(0, $poll['voters_count']);
		self::assertFalse($poll['voted']);
		self::assertSame([], $poll['own_votes']);
		self::assertSame([
			['title' => 'Yes', 'votes_count' => 0],
			['title' => 'No', 'votes_count' => 0],
		], $poll['options']);
		self::assertSame([], $poll['emojis']);

		$shown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
		));
		self::assertSame($poll, $shown->decodedBody()['poll']);

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		));
		self::assertSame($poll, $timeline->decodedBody()[0]['poll']);
	}

	public function testMastodonHashtagTimelineIsPublicAndPagesWithMaxId(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$older = $this->createStatus($app, ['status' => 'Older #Core'])->decodedBody();
		$this->clock->advance(1);
		$newer = $this->createStatus($app, ['status' => 'Newer #core'])->decodedBody();
		$private = $this->createStatus($app, [
			'status' => 'Private #core',
			'visibility' => 'private',
		])->decodedBody();

		$path = MastodonApiConfig::DEFAULT_PREFIX . '/timelines/tag/core';
		$first = $app->handle(new Request('GET', $path, ['limit' => '1']));
		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame([$newer['id']], array_column($first->decodedBody(), 'id'));
		self::assertStringContainsString('limit=1&max_id=' . $newer['id'], (string) $first->header('Link'));

		$second = $app->handle(new Request('GET', $path, ['limit' => '1', 'max_id' => $newer['id']]));
		self::assertSame([$older['id']], array_column($second->decodedBody(), 'id'));
		self::assertNotContains($private['id'], array_column($first->decodedBody(), 'id'));

		$forward = $app->handle(new Request('GET', $path, ['since_id' => $older['id']]));
		self::assertSame(200, $forward->status, json_encode($forward->decodedBody()));
		self::assertSame([$newer['id']], array_column($forward->decodedBody(), 'id'));

		$forwardMin = $app->handle(new Request('GET', $path, ['min_id' => $older['id']]));
		self::assertSame(200, $forwardMin->status, json_encode($forwardMin->decodedBody()));
		self::assertSame([$newer['id']], array_column($forwardMin->decodedBody(), 'id'));
		self::assertSame(422, $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/timelines/tag/!'))->status);
	}

	public function testPersonalDomainHidesApplyToThePublicAndHashtagTimelines(): void
	{
		$actorId = 'https://remote.example/users/carol';
		$remoteObjectId = 'https://remote.example/notes/hidden-parent';
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/hidden-parent',
			objectId: $remoteObjectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'remote parent',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			audience: Visibility::Public,
		));
		$hides = new InMemoryHiddenDomainRepository();
		$hides->save(new HiddenDomain('alice', 'remote.example', $this->clock->now()));

		$app = $this->app(
			actors: ['alice', 'bob'],
			remotePostRepository: $remotePosts,
			remoteActors: (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
				actorId: $actorId,
				keyId: $actorId . '#main-key',
				inboxUrl: $actorId . '/inbox',
				publicKeyPem: "-----BEGIN PUBLIC KEY-----\nfixture\n-----END PUBLIC KEY-----\n",
			)),
			hiddenDomainRepository: $hides,
		);

		// Bob's public reply carries the hidden domain as its remote parent
		// author; his plain post does not.
		$reply = $this->createStatus($app, [
			'status' => 'a reply into the hidden domain #core',
			'in_reply_to_id' => $remoteObjectId,
		], userId: 'bob')->decodedBody();
		$plain = $this->createStatus($app, ['status' => 'plain #core'], userId: 'bob')->decodedBody();

		$timeline = static function (?string $userId) use ($app): array {
			$response = $app->handle(new Request(
				'GET',
				MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
				userId: $userId,
				scopes: $userId === null ? [] : ['read:statuses'],
			));
			self::assertSame(200, $response->status, $response->body);

			return array_column($response->decodedBody(), 'id');
		};
		$tagged = static function (?string $userId) use ($app): array {
			$response = $app->handle(new Request(
				'GET',
				MastodonApiConfig::DEFAULT_PREFIX . '/timelines/tag/core',
				userId: $userId,
				scopes: $userId === null ? [] : ['read:statuses'],
			));
			self::assertSame(200, $response->status, $response->body);

			return array_column($response->decodedBody(), 'id');
		};

		foreach ([$timeline, $tagged] as $read) {
			// Anonymous reads and readers without the hide keep both posts.
			self::assertEqualsCanonicalizing([$reply['id'], $plain['id']], $read(null));
			self::assertEqualsCanonicalizing([$reply['id'], $plain['id']], $read('bob'));

			// Alice hid remote.example, so the reply into it is gone for her.
			self::assertSame([$plain['id']], $read('alice'));
		}
	}

	public function testPollAcceptsJsonAndAnExplicitExpiry(): void
	{
		$app = $this->app();
		$response = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'status' => 'JSON poll',
				'poll' => [
					'options' => ['A', 'B', 'C'],
					'expires_at' => '2026-11-11T12:00:00Z',
				],
			], JSON_THROW_ON_ERROR),
			userId: 'alice',
			scopes: ['write:statuses'],
		));

		self::assertSame(200, $response->status);
		self::assertSame('2026-11-11T12:00:00.000Z', $response->decodedBody()['poll']['expires_at']);
		self::assertCount(3, $response->decodedBody()['poll']['options']);
	}

	public function testPollValidationCreatesNoPartialStatus(): void
	{
		$app = $this->app();

		$invalidPolls = [
			['options' => ['only one'], 'expires_in' => '3600'],
			['options' => ['1', '2', '3', '4', '5'], 'expires_in' => '3600'],
			['options' => ['yes', '   '], 'expires_in' => '3600'],
			['options' => ['yes', str_repeat('x', 51)], 'expires_in' => '3600'],
			['options' => ['yes', 'no']],
			['options' => ['yes', 'no'], 'expires_in' => '299'],
			['options' => ['yes', 'no'], 'expires_in' => '604801'],
			['options' => ['yes', 'no'], 'expires_in' => '3600', 'multiple' => 'maybe'],
		];

		foreach ($invalidPolls as $poll) {
			$response = $this->createStatus($app, ['status' => 'invalid poll', 'poll' => $poll]);
			self::assertSame(422, $response->status);
			self::assertSame('validation_failed', $response->decodedBody()['error']['code']);
		}

		$scalar = $this->createStatus($app, ['status' => 'invalid poll', 'poll' => 'not an object']);
		self::assertSame(422, $scalar->status);
		self::assertSame(
			[],
			$app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public'))->decodedBody(),
		);
	}

	public function testPollExpiresWithoutAScheduledJob(): void
	{
		$app = $this->app();
		$status = $this->createStatus($app, [
			'status' => 'expires soon',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '300',
			],
		])->decodedBody();

		$this->clock->advance(299);
		self::assertFalse($app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
		))->decodedBody()['poll']['expired']);

		$this->clock->advance(1);
		self::assertTrue($app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
		))->decodedBody()['poll']['expired']);
	}

	public function testPollCreationRequiresAuthTheWriteScopeAndTheFeatureFlag(): void
	{
		$fields = [
			'status' => 'protected poll',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
			],
		];
		$app = $this->app();

		self::assertSame(401, $this->createStatus($app, $fields, userId: null)->status);

		$wrongScope = $this->createStatus($app, $fields, scopes: ['read:statuses']);
		self::assertSame(403, $wrongScope->status, $wrongScope->body);
		self::assertSame('insufficient_scope', $wrongScope->decodedBody()['error']['code']);

		$disabled = $this->app(enabled: false);
		$off = $this->createStatus($disabled, $fields);
		self::assertSame(404, $off->status);
		self::assertSame('mastodon_api_disabled', $off->decodedBody()['error']['code']);

		self::assertSame([], $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		))->decodedBody());
	}

	public function testAPollRetryWithTheSameIdempotencyKeyDoesNotDuplicateThePoll(): void
	{
		$app = $this->app();
		$fields = [
			'status' => 'idempotent poll',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
			],
		];
		$first = $this->createStatus($app, $fields, ['Idempotency-Key' => 'poll-key']);
		$second = $this->createStatus($app, $fields, ['Idempotency-Key' => 'poll-key']);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(200, $second->status);
		self::assertSame($first->decodedBody()['id'], $second->decodedBody()['id']);
		self::assertSame($first->decodedBody()['poll'], $second->decodedBody()['poll']);
		self::assertCount(1, $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		))->decodedBody());
	}

	public function testAnIdempotencyKeyReturnsTheSameStatus(): void
	{
		$app = $this->app();
		$first = $this->createStatus(
			$app,
			['status' => 'once'],
			['Idempotency-Key' => 'client-key-1'],
		);
		$second = $this->createStatus(
			$app,
			['status' => 'once'],
			['Idempotency-Key' => 'client-key-1'],
		);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(200, $second->status);
		self::assertSame($first->decodedBody()['id'], $second->decodedBody()['id']);

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		));
		self::assertCount(1, $timeline->decodedBody());
	}

	public function testAnIdempotencyKeyWithADifferentPayloadIsAConflict(): void
	{
		$app = $this->app();
		$first = $this->createStatus(
			$app,
			['status' => 'original body'],
			['Idempotency-Key' => 'conflict-key'],
		);
		$second = $this->createStatus(
			$app,
			['status' => 'different body'],
			['Idempotency-Key' => 'conflict-key'],
		);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(409, $second->status);
		self::assertSame('idempotency_conflict', $second->decodedBody()['error']['code'] ?? null);

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		));
		self::assertCount(1, $timeline->decodedBody());
	}

	public function testAnIdempotencyKeyComparingPayloadsNormalizesLikeCreation(): void
	{
		$app = $this->app();
		$fields = [
			'status' => '  padded body  ',
			'language' => 'en',
		];
		$first = $this->createStatus($app, $fields, ['Idempotency-Key' => 'normalize-key']);
		// A retry may carry the same semantic payload with different padding;
		// PostService trims on create, so the fingerprint must too.
		$second = $this->createStatus(
			$app,
			['status' => 'padded body', 'language' => ' en '],
			['Idempotency-Key' => 'normalize-key'],
		);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(200, $second->status, json_encode($second->decodedBody()));
		self::assertSame($first->decodedBody()['id'], $second->decodedBody()['id']);
	}

	public function testAScheduledStatusRetryWithTheSameIdempotencyKeyDoesNotDuplicate(): void
	{
		$app = $this->app();
		$fields = [
			'status' => 'later body',
			'scheduled_at' => '2026-11-11T11:00:00Z',
		];
		$first = $this->createStatus($app, $fields, ['Idempotency-Key' => 'sched-key']);
		$second = $this->createStatus($app, $fields, ['Idempotency-Key' => 'sched-key']);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(200, $second->status, json_encode($second->decodedBody()));
		self::assertSame($first->decodedBody()['id'], $second->decodedBody()['id']);

		$list = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/scheduled_statuses',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertCount(1, $list->decodedBody());
	}

	public function testAScheduledStatusIdempotencyKeyWithADifferentPayloadIsAConflict(): void
	{
		$app = $this->app();
		$first = $this->createStatus(
			$app,
			['status' => 'first', 'scheduled_at' => '2026-11-11T11:00:00Z'],
			['Idempotency-Key' => 'sched-conflict'],
		);
		$second = $this->createStatus(
			$app,
			['status' => 'second', 'scheduled_at' => '2026-11-11T11:00:00Z'],
			['Idempotency-Key' => 'sched-conflict'],
		);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(409, $second->status);
		self::assertSame('idempotency_conflict', $second->decodedBody()['error']['code'] ?? null);
	}

	public function testPaginationUsesTheStatusIdAndReturnsALink(): void
	{
		$app = $this->app();
		$ids = [];
		foreach (['one', 'two', 'three'] as $content) {
			$ids[] = $this->createStatus($app, ['status' => $content])->decodedBody()['id'];
			$this->clock->advance(1);
		}

		$first = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
			['limit' => '2'],
		));
		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertCount(2, $first->decodedBody());
		self::assertSame([$ids[2], $ids[1]], array_column($first->decodedBody(), 'id'));
		self::assertStringContainsString('max_id=' . rawurlencode($ids[1]), (string) $first->header('Link'));

		$second = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
			['limit' => '2', 'max_id' => $ids[1]],
		));
		self::assertSame(200, $second->status);
		self::assertSame([$ids[0]], array_column($second->decodedBody(), 'id'));
	}

	public function testSinceIdReturnsOnlyNewerStatusesAndLimitIsClamped(): void
	{
		$app = $this->app();
		$ids = [];
		foreach (['one', 'two', 'three'] as $content) {
			$ids[] = $this->createStatus($app, ['status' => $content])->decodedBody()['id'];
			$this->clock->advance(1);
		}

		$since = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
			['since_id' => $ids[0], 'limit' => '100'],
		));
		self::assertSame(200, $since->status);
		self::assertSame([$ids[2], $ids[1]], array_column($since->decodedBody(), 'id'));

		$unknown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
			['max_id' => 'does-not-exist'],
		));
		self::assertSame(404, $unknown->status);
	}

	public function testJsonAndMediaValidationDoNotCreateAPost(): void
	{
		$app = $this->app();
		$created = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['status' => 'json body'], JSON_THROW_ON_ERROR),
			userId: 'alice',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $created->status);

		$invalidMedia = $this->createStatus($app, [
			'status' => 'bad media',
			'media_ids' => ['missing-attachment'],
		]);
		self::assertSame(422, $invalidMedia->status);
		self::assertSame('validation_failed', $invalidMedia->decodedBody()['error']['code']);

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		));
		self::assertCount(1, $timeline->decodedBody());
		self::assertSame('<p>json body</p>', $timeline->decodedBody()[0]['content']);
	}

	public function testMediaUploadStoresAPresentedAttachmentAndCanBeUsedInAStatus(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);
		$png = $this->png();

		$response = $this->upload($app, $png, 'a mastodon image');

		self::assertSame(200, $response->status);
		$media = $response->decodedBody();
		self::assertSame('image', $media['type']);
		self::assertSame('a mastodon image', $media['description']);
		self::assertSame(32, $media['meta']['original']['width']);
		self::assertSame(32, $media['meta']['original']['height']);
		self::assertStringStartsWith('https://social.example/api/v1/media/', $media['url']);
		self::assertStringEndsWith('?variant=thumbnail', $media['preview_url']);
		self::assertSame(1, $attachments->count());

		$stored = $attachments->find($media['id']);
		self::assertNotNull($stored);
		self::assertSame('alice', $stored->ownerId);
		self::assertSame('a mastodon image', $stored->altText);
		self::assertSame([
			'media/' . $media['id'] . '/original.png',
			'media/' . $media['id'] . '/thumbnail.png',
		], $blobs->list('media/' . $media['id']));

		$fetched = $app->handle(new Request('GET', $media['url']));
		self::assertSame(200, $fetched->status);
		self::assertSame($png, $fetched->body);

		$created = $this->createStatus($app, [
			'status' => 'with an uploaded image',
			'media_ids' => [$media['id']],
		]);
		self::assertSame(200, $created->status);
		$projected = $created->decodedBody()['media_attachments'];
		self::assertCount(1, $projected);
		self::assertSame($media['id'], $projected[0]['id']);
		self::assertSame('a mastodon image', $projected[0]['description']);
	}

	public function testMediaUploadRequiresAuthAndTheWriteMediaScope(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);

		$anonymous = $this->upload($app, $this->png(), userId: null);
		self::assertSame(401, $anonymous->status);
		self::assertSame('authentication_required', $anonymous->decodedBody()['error']['code']);

		$wrongScope = $this->upload($app, $this->png(), scopes: ['write:statuses']);
		self::assertSame(403, $wrongScope->status, $wrongScope->body);
		self::assertSame('insufficient_scope', $wrongScope->decodedBody()['error']['code']);
		self::assertSame(0, $attachments->count());
		self::assertSame([], $blobs->list('media'));

		$parentScope = $this->upload($app, $this->png(), scopes: ['write']);
		self::assertSame(200, $parentScope->status);
		self::assertSame(1, $attachments->count());
	}

	public function testMediaUploadIsDisabledBeforeAuth(): void
	{
		$app = $this->app(enabled: false);

		$response = $this->upload($app, $this->png(), userId: null);

		self::assertSame(404, $response->status);
		self::assertSame('mastodon_api_disabled', $response->decodedBody()['error']['code']);
	}

	public function testMediaUploadRejectsMissingInvalidCorruptAndOversizedFilesWithoutRows(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);

		$missing = $this->upload($app, null, 'no file');
		self::assertSame(422, $missing->status);
		self::assertSame('validation_failed', $missing->decodedBody()['error']['code']);
		self::assertArrayHasKey('file', $missing->decodedBody()['error']['fields']);

		$invalid = $this->upload($app, 'not an image');
		self::assertSame(422, $invalid->status);
		self::assertArrayHasKey('file', $invalid->decodedBody()['error']['fields']);

		$corrupt = $this->upload($app, "\x89PNG\r\n\x1a\nnot-really-a-png");
		self::assertSame(422, $corrupt->status);
		self::assertArrayHasKey('file', $corrupt->decodedBody()['error']['fields']);

		$oversized = $this->upload($app, str_repeat('a', Attachment::MAX_REQUEST_BYTES + 200_000));
		self::assertSame(413, $oversized->status);
		self::assertSame('payload_too_large', $oversized->decodedBody()['error']['code']);

		self::assertSame(0, $attachments->count());
		self::assertSame([], $blobs->list('media'));
	}

	public function testMediaUploadIdempotencyReturnsTheSameAttachment(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);

		$first = $this->upload($app, $this->png(), 'retry me', ['Idempotency-Key' => 'media-key-1']);
		$second = $this->upload($app, $this->png(), 'retry me', ['Idempotency-Key' => 'media-key-1']);

		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(200, $second->status);
		self::assertSame($first->decodedBody()['id'], $second->decodedBody()['id']);
		self::assertSame(1, $attachments->count());
		self::assertCount(2, $blobs->list('media'));

		$third = $this->upload($app, $this->png(), 'different intent', ['Idempotency-Key' => 'media-key-2']);
		self::assertSame(200, $third->status);
		self::assertNotSame($first->decodedBody()['id'], $third->decodedBody()['id']);
		self::assertSame(2, $attachments->count());
	}

	public function testMediaDescriptionCanBeUpdatedAndClearedWithoutChangingBlobs(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);
		$uploaded = $this->upload($app, $this->png(), 'old description')->decodedBody();
		$keys = $blobs->list('media/' . $uploaded['id']);

		$updated = $this->updateMedia($app, $uploaded['id'], ['description' => 'new description']);

		self::assertSame(200, $updated->status);
		self::assertSame($uploaded['id'], $updated->decodedBody()['id']);
		self::assertSame('new description', $updated->decodedBody()['description']);
		self::assertSame($uploaded['url'], $updated->decodedBody()['url']);
		self::assertSame('new description', $attachments->find($uploaded['id'])?->altText);
		self::assertSame(1, $attachments->count());
		self::assertSame($keys, $blobs->list('media/' . $uploaded['id']));

		$unchanged = $this->updateMedia($app, $uploaded['id'], []);
		self::assertSame('new description', $unchanged->decodedBody()['description']);

		$cleared = $this->updateMedia($app, $uploaded['id'], ['description' => '']);
		self::assertNull($cleared->decodedBody()['description']);
		self::assertNull($attachments->find($uploaded['id'])?->altText);
	}

	public function testMediaUpdateAcceptsFormAndMultipartFields(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);
		$uploaded = $this->upload($app, $this->png())->decodedBody();

		$form = $app->handle(new Request(
			method: 'PUT',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/media/' . $uploaded['id'],
			headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: 'description=form+description&focus=0.5%2C0.5',
			userId: 'alice',
			scopes: ['write:media'],
		));
		self::assertSame(200, $form->status);
		self::assertSame('form description', $form->decodedBody()['description']);

		$boundary = '----AlohaSocialMediaUpdate' . bin2hex(random_bytes(8));
		$body = '--' . $boundary . "\r\n"
			. "Content-Disposition: form-data; name=\"alt_text\"\r\n\r\n"
			. "multipart description\r\n"
			. '--' . $boundary . "--\r\n";
		$multipart = $app->handle(new Request(
			method: 'PUT',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/media/' . $uploaded['id'],
			headers: ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
			body: $body,
			userId: 'alice',
			scopes: ['write:media'],
		));
		self::assertSame(200, $multipart->status);
		self::assertSame('multipart description', $multipart->decodedBody()['description']);
	}

	public function testMediaUpdateRejectsForeignAttachedMissingAndBinaryChanges(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs, actors: ['alice', 'bob']);
		$uploaded = $this->upload($app, $this->png(), 'owned by alice')->decodedBody();

		$foreign = $this->updateMedia($app, $uploaded['id'], ['description' => 'not mine'], userId: 'bob');
		self::assertSame(404, $foreign->status);
		self::assertSame('owned by alice', $attachments->find($uploaded['id'])?->altText);

		$missing = $this->updateMedia($app, 'missing', ['description' => 'nothing']);
		self::assertSame(404, $missing->status);

		$binary = $this->updateMedia($app, $uploaded['id'], ['file' => 'replacement']);
		self::assertSame(422, $binary->status);
		self::assertSame('unsupported_parameter', $binary->decodedBody()['error']['code']);

		$invalid = $this->updateMedia($app, $uploaded['id'], ['description' => ['not a string']]);
		self::assertSame(422, $invalid->status);
		self::assertArrayHasKey('description', $invalid->decodedBody()['error']['fields']);

		$long = $this->updateMedia($app, $uploaded['id'], [
			'description' => str_repeat('a', Attachment::MAX_ALT_TEXT_LENGTH + 1),
		]);
		self::assertSame(422, $long->status);
		self::assertArrayHasKey('description', $long->decodedBody()['error']['fields']);

		$created = $this->createStatus($app, [
			'status' => 'attached',
			'media_ids' => [$uploaded['id']],
		])->decodedBody();
		$attached = $this->updateMedia($app, $uploaded['id'], ['description' => 'too late']);
		self::assertSame(404, $attached->status);
		self::assertSame('owned by alice', $attachments->find($uploaded['id'])?->altText);
		self::assertSame($uploaded['id'], $created['media_attachments'][0]['id']);
	}

	public function testMediaDeleteRemovesOnlyUnattachedOwnedMedia(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs, actors: ['alice', 'bob']);
		$uploaded = $this->upload($app, $this->png())->decodedBody();

		$deleted = $this->deleteMedia($app, $uploaded['id']);
		self::assertSame(200, $deleted->status);
		self::assertSame('{}', $deleted->body);
		self::assertNull($attachments->find($uploaded['id']));
		self::assertSame(0, $attachments->count());
		self::assertSame([], $blobs->list('media/' . $uploaded['id']));
		self::assertSame(404, $this->deleteMedia($app, $uploaded['id'])->status);

		$attachedUpload = $this->upload($app, $this->png(), 'attached')->decodedBody();
		$this->createStatus($app, [
			'status' => 'keeps media',
			'media_ids' => [$attachedUpload['id']],
		]);
		$attached = $this->deleteMedia($app, $attachedUpload['id']);
		self::assertSame(422, $attached->status);
		self::assertSame('validation_failed', $attached->decodedBody()['error']['code']);
		self::assertNotNull($attachments->find($attachedUpload['id']));
		self::assertCount(2, $blobs->list('media/' . $attachedUpload['id']));

		$foreignUpload = $this->upload($app, $this->png(), 'foreign')->decodedBody();
		$foreign = $this->deleteMedia($app, $foreignUpload['id'], userId: 'bob');
		self::assertSame(404, $foreign->status);
		self::assertNotNull($attachments->find($foreignUpload['id']));
	}

	public function testMediaUpdateAndDeleteRequireAuthScopeAndTheFeatureFlag(): void
	{
		$attachments = new InMemoryAttachmentRepository();
		$blobs = new InMemoryBlobStore();
		$app = $this->app(attachments: $attachments, blobs: $blobs);
		$uploaded = $this->upload($app, $this->png())->decodedBody();

		$anonymousUpdate = $this->updateMedia($app, $uploaded['id'], ['description' => 'no auth'], userId: null);
		self::assertSame(401, $anonymousUpdate->status);
		$wrongUpdateScope = $this->updateMedia($app, $uploaded['id'], ['description' => 'no scope'], scopes: ['write:statuses']);
		self::assertSame(403, $wrongUpdateScope->status);
		$anonymousDelete = $this->deleteMedia($app, $uploaded['id'], userId: null);
		self::assertSame(401, $anonymousDelete->status);
		$wrongDeleteScope = $this->deleteMedia($app, $uploaded['id'], scopes: ['write:statuses']);
		self::assertSame(403, $wrongDeleteScope->status);
		self::assertNotNull($attachments->find($uploaded['id']));

		$parentUpdate = $this->updateMedia($app, $uploaded['id'], ['description' => 'parent'], scopes: ['write']);
		self::assertSame(200, $parentUpdate->status);

		$disabled = $this->app(enabled: false);
		$disabledUpdate = $this->updateMedia($disabled, $uploaded['id'], ['description' => 'off']);
		self::assertSame(404, $disabledUpdate->status);
		self::assertSame('mastodon_api_disabled', $disabledUpdate->decodedBody()['error']['code']);
		$disabledDelete = $this->deleteMedia($disabled, $uploaded['id']);
		self::assertSame(404, $disabledDelete->status);
		self::assertSame('mastodon_api_disabled', $disabledDelete->decodedBody()['error']['code']);
	}

	public function testFavouriteAndUnfavouriteAreIdempotentAndProjected(): void
	{
		$favourites = new InMemoryFavouriteRepository();
		$app = $this->app(favourites: $favourites);
		$this->showCounts($app, 'alice', 'bob');
		$status = $this->createStatus($app, ['status' => 'favourite me'])->decodedBody();

		$first = $this->favourite($app, $status['id']);
		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertTrue($first->decodedBody()['favourited']);
		self::assertSame(1, $first->decodedBody()['favourites_count']);
		self::assertSame(1, $favourites->countForPost($status['id']));

		$again = $this->favourite($app, $status['id']);
		self::assertSame(200, $again->status);
		self::assertSame(1, $again->decodedBody()['favourites_count']);
		self::assertSame(1, $favourites->countForPost($status['id']));

		$ownerView = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'alice',
		));
		self::assertTrue($ownerView->decodedBody()['favourited']);

		$otherView = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'bob',
		));
		self::assertFalse($otherView->decodedBody()['favourited']);
		self::assertSame(1, $otherView->decodedBody()['favourites_count']);

		$timeline = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public'));
		self::assertSame(1, $timeline->decodedBody()[0]['favourites_count']);
		self::assertFalse($timeline->decodedBody()[0]['favourited']);

		$unfavourite = $this->favourite($app, $status['id'], 'unfavourite');
		self::assertSame(200, $unfavourite->status);
		self::assertFalse($unfavourite->decodedBody()['favourited']);
		self::assertSame(0, $unfavourite->decodedBody()['favourites_count']);
		self::assertSame(0, $favourites->countForPost($status['id']));

		$againUnfavourite = $this->favourite($app, $status['id'], 'unfavourite');
		self::assertSame(200, $againUnfavourite->status);
		self::assertSame(0, $againUnfavourite->decodedBody()['favourites_count']);
	}

	public function testNotificationsPresentLocalStatusesInOneBatch(): void
	{
		$favourites = new CountingFavouriteRepository();
		$app = $this->app(favourites: $favourites, actors: ['alice', 'bob', 'carol', 'dave']);
		$this->showCounts($app, 'bob');
		$status = $this->createStatus($app, ['status' => 'notify batch'], userId: 'bob')->decodedBody();

		foreach (['alice', 'carol', 'dave'] as $actor) {
			$favourited = $this->favourite($app, $status['id'], userId: $actor);
			self::assertSame(200, $favourited->status, $favourited->body);
		}

		$favourites->resetCounts();
		$notifications = $this->notifications($app, userId: 'bob');
		self::assertSame(200, $notifications->status, $notifications->body);
		$body = $notifications->decodedBody();
		self::assertCount(3, $body);
		foreach ($body as $notification) {
			self::assertSame($status['id'], $notification['status']['id']);
			self::assertSame(3, $notification['status']['favourites_count']);
		}
		self::assertSame(0, $favourites->countForPostCalls, 'notification presentation must not count favourites per notification');
		self::assertSame(1, $favourites->countsForPostsCalls, 'notification presentation must count favourites in one batch');
	}

	public function testFavouritedByProjectsAccountsInOneBatch(): void
	{
		$profiles = new CountingBatchProfileProvider(new InMemoryLocalActorProfileProvider());
		$app = $this->app(
			actors: ['alice', 'bob', 'carol', 'dave'],
			localProfiles: $profiles,
		);
		$status = $this->createStatus($app, ['status' => 'favourite batch'], userId: 'bob')->decodedBody();
		foreach (['alice', 'carol', 'dave'] as $actor) {
			self::assertSame(200, $this->favourite($app, $status['id'], userId: $actor)->status);
		}

		$profiles->resetCounts();
		$response = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode((string) $status['id']) . '/favourited_by',
			userId: 'bob',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $response->status, $response->body);
		$accounts = $response->decodedBody();
		self::assertCount(3, $accounts);
		$ids = array_column($accounts, 'id');
		sort($ids);
		self::assertSame(['alice', 'carol', 'dave'], $ids);
		self::assertSame(0, $profiles->profileCalls, 'favourited_by must not resolve profiles per account');
		self::assertSame(1, $profiles->batchCalls, 'favourited_by must load profiles in one batch');
	}

	public function testMutesListProjectsAccountsInOneBatch(): void
	{
		$profiles = new CountingBatchProfileProvider(new InMemoryLocalActorProfileProvider());
		$app = $this->app(
			actors: ['alice', 'bob', 'carol'],
			localProfiles: $profiles,
		);
		foreach (['bob', 'carol'] as $target) {
			self::assertSame(200, $this->muteAccount($app, $target)->status);
		}

		$profiles->resetCounts();
		$response = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/mutes',
			userId: 'alice',
			scopes: ['read:mutes'],
		));
		self::assertSame(200, $response->status, $response->body);
		$accounts = $response->decodedBody();
		self::assertCount(2, $accounts);
		$ids = array_column($accounts, 'id');
		sort($ids);
		self::assertSame(['bob', 'carol'], $ids);
		self::assertSame(0, $profiles->profileCalls, 'the mutes list must not resolve profiles per account');
		self::assertSame(1, $profiles->batchCalls, 'the mutes list must load profiles in one batch');
	}

	public function testFavouriteCreatesOneNotificationForTheAuthorAndSurvivesUnfavourite(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$this->showCounts($app, 'alice', 'bob');
		$status = $this->createStatus($app, ['status' => 'notify bob'], userId: 'bob')->decodedBody();

		$this->favourite($app, $status['id']);
		$this->favourite($app, $status['id']);

		$notifications = $this->notifications($app, userId: 'bob');
		self::assertSame(200, $notifications->status);
		self::assertCount(1, $notifications->decodedBody());
		$notification = $notifications->decodedBody()[0];
		self::assertSame('favourite', $notification['type']);
		self::assertSame('alice', $notification['account']['id']);
		self::assertSame('alice', $notification['account']['acct']);
		self::assertSame($status['id'], $notification['status']['id']);
		self::assertFalse($notification['status']['favourited']);
		self::assertSame(1, $notification['status']['favourites_count']);
		self::assertSame('2026-11-11T10:00:00.000Z', $notification['created_at']);
		self::assertStringStartsWith('notification-', $notification['id']);

		$this->favourite($app, $status['id'], 'unfavourite');
		self::assertCount(1, $this->notifications($app, userId: 'bob')->decodedBody());
		self::assertCount(0, $this->notifications($app, userId: 'alice')->decodedBody());

		$deleted = $app->handle(new Request(
			method: 'DELETE',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(204, $deleted->status);
		$afterDelete = $this->notifications($app, userId: 'bob');
		self::assertCount(1, $afterDelete->decodedBody());
		self::assertArrayNotHasKey('status', $afterDelete->decodedBody()[0]);

		$own = $this->createStatus($app, ['status' => 'do not notify myself'])->decodedBody();
		$this->favourite($app, $own['id']);
		self::assertCount(0, $this->notifications($app, userId: 'alice')->decodedBody());
	}

	public function testRemoteMentionNotificationEmbedsTheStatusOnlyForAFollower(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$objectId = 'https://remote.example/notes/reply';
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/reply',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'A remote reply to Alice',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		$notifications = new InMemoryNotificationRepository();
		$notifications->insert(new Notification(
			id: 'notification-remote-mention',
			recipientId: 'alice',
			actorId: $actorId,
			type: NotificationType::Mention,
			postId: $objectId,
			createdAt: $this->clock->now(),
		));
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));

		$app = $this->app(
			followingRepository: $following,
			remotePostRepository: $remotePosts,
			notificationRepository: $notifications,
		);
		$visible = $this->notifications($app);
		self::assertSame(200, $visible->status);
		self::assertSame('<p>A remote reply to Alice</p>', $visible->decodedBody()[0]['status']['content']);
		self::assertSame($objectId, $visible->decodedBody()[0]['status']['id']);

		$unfollowed = $this->notifications($this->app(
			followingRepository: new InMemoryFollowingRepository(),
			remotePostRepository: $remotePosts,
			notificationRepository: $notifications,
		));
		self::assertSame(200, $unfollowed->status);
		self::assertArrayNotHasKey('status', $unfollowed->decodedBody()[0]);
	}

	public function testFollowNotificationsAreFilteredAndPaginated(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$status = $this->createStatus($app, ['status' => 'many notifications'], userId: 'bob')->decodedBody();

		$this->followAccount($app, 'bob');
		$this->followAccount($app, 'bob');
		$this->followAccount($app, 'alice', userId: 'bob');
		$this->favourite($app, $status['id']);
		$this->favourite($app, $status['id'], userId: 'carol');
		$this->favourite($app, $status['id'], userId: 'dave');

		$all = $this->notifications($app, userId: 'bob');
		self::assertCount(4, $all->decodedBody());
		self::assertNotNull($all->header('Link'));

		$firstPage = $this->notifications($app, ['limit' => '2'], userId: 'bob');
		self::assertCount(2, $firstPage->decodedBody());
		self::assertStringContainsString('limit=2&max_id=', (string) $firstPage->header('Link'));

		$secondPage = $this->notifications($app, [
			'limit' => '2',
			'max_id' => $firstPage->decodedBody()[1]['id'],
		], userId: 'bob');
		self::assertCount(2, $secondPage->decodedBody());
		self::assertNotSame($firstPage->decodedBody()[0]['id'], $secondPage->decodedBody()[0]['id']);

		$newer = $this->notifications($app, [
			'since_id' => $secondPage->decodedBody()[1]['id'],
		], userId: 'bob');
		self::assertCount(3, $newer->decodedBody());
		$newerWithMin = $this->notifications($app, [
			'min_id' => $secondPage->decodedBody()[1]['id'],
		], userId: 'bob');
		self::assertCount(3, $newerWithMin->decodedBody());

		$follows = $this->notifications($app, ['types' => ['follow']], userId: 'bob');
		self::assertCount(1, $follows->decodedBody());
		self::assertSame('follow', $follows->decodedBody()[0]['type']);
		self::assertArrayNotHasKey('status', $follows->decodedBody()[0]);
		self::assertStringContainsString('types%5B0%5D=follow', (string) $follows->header('Link'));

		$withoutFavourites = $this->notifications($app, ['exclude_types' => ['favourite']], userId: 'bob');
		self::assertCount(1, $withoutFavourites->decodedBody());
		self::assertSame('follow', $withoutFavourites->decodedBody()[0]['type']);

		$unknownType = $this->notifications($app, ['types' => ['mention']], userId: 'bob');
		self::assertSame(200, $unknownType->status);
		self::assertSame([], $unknownType->decodedBody());
	}

	public function testNotificationCanBeProjectedByIdOnlyForItsVisibleRecipient(): void
	{
		$notifications = new InMemoryNotificationRepository();
		$notifications->insert(new Notification(
			id: 'older-notification',
			recipientId: 'alice',
			actorId: 'bob',
			type: NotificationType::Follow,
			postId: null,
			createdAt: $this->clock->now(),
		));
		$notifications->insert(new Notification(
			id: 'hidden-notification',
			recipientId: 'alice',
			actorId: 'bob',
			type: NotificationType::Follow,
			postId: null,
			createdAt: $this->clock->now(),
			status: NotificationRecordStatus::Dropped,
		));
		$notifications->insert(new Notification(
			id: 'foreign-notification',
			recipientId: 'bob',
			actorId: 'alice',
			type: NotificationType::Follow,
			postId: null,
			createdAt: $this->clock->now(),
		));
		$notifications->insert(new Notification(
			id: 'read-notification',
			recipientId: 'alice',
			actorId: 'bob',
			type: NotificationType::Follow,
			postId: null,
			createdAt: $this->clock->now(),
			readAt: $this->clock->now(),
		));
		$app = $this->app(notificationRepository: $notifications);

		$visible = $app->mastodon?->notificationById('alice', 'older-notification');
		self::assertIsArray($visible);
		self::assertSame('older-notification', $visible['id']);
		self::assertSame('follow', $visible['type']);
		self::assertNull($app->mastodon?->notificationById('alice', 'hidden-notification'));
		self::assertNull($app->mastodon?->notificationById('alice', 'foreign-notification'));
		self::assertNull($app->mastodon?->notificationById('alice', 'read-notification'));
	}

	public function testDismissClearAndUnreadCountFollowTheReadMarker(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$status = $this->createStatus($app, ['status' => 'read me'], userId: 'bob')->decodedBody();

		$this->followAccount($app, 'bob');
		$this->favourite($app, $status['id']);

		$all = $this->notifications($app, userId: 'bob');
		self::assertSame(200, $all->status);
		self::assertCount(2, $all->decodedBody());
		self::assertTrue($all->decodedBody()[0]['unread']);
		$dismissedId = $all->decodedBody()[0]['id'];

		$count = $this->unreadCount($app, userId: 'bob');
		self::assertSame(200, $count->status);
		self::assertSame(2, $count->decodedBody()['count']);

		$dismissed = $this->dismissNotification($app, $dismissedId, userId: 'bob');
		self::assertSame(200, $dismissed->status);
		self::assertSame([], $dismissed->decodedBody());

		$again = $this->dismissNotification($app, $dismissedId, userId: 'bob');
		self::assertSame(200, $again->status);
		self::assertSame([], $again->decodedBody());

		$remaining = $this->notifications($app, userId: 'bob');
		self::assertCount(1, $remaining->decodedBody());
		self::assertNotSame($dismissedId, $remaining->decodedBody()[0]['id']);
		self::assertTrue($remaining->decodedBody()[0]['unread']);
		self::assertSame(1, $this->unreadCount($app, userId: 'bob')->decodedBody()['count']);

		$cleared = $this->clearNotifications($app, userId: 'bob');
		self::assertSame(200, $cleared->status);
		self::assertSame([], $cleared->decodedBody());
		self::assertSame(0, $this->unreadCount($app, userId: 'bob')->decodedBody()['count']);
		self::assertSame([], $this->notifications($app, userId: 'bob')->decodedBody());

		$clearAgain = $this->clearNotifications($app, userId: 'bob');
		self::assertSame(200, $clearAgain->status);
		self::assertSame(200, $this->dismissNotification($app, $dismissedId, userId: 'bob')->status);

		// A new event after clear is a new row and is unread again.
		$this->followAccount($app, 'bob', userId: 'carol');
		self::assertSame(1, $this->unreadCount($app, userId: 'bob')->decodedBody()['count']);
		self::assertCount(1, $this->notifications($app, userId: 'bob')->decodedBody());
	}

	public function testDismissAndClearCannotTouchAnotherAccountsNotifications(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$this->followAccount($app, 'alice', userId: 'bob');
		$aliceNotification = $this->notifications($app, userId: 'alice')->decodedBody()[0];

		$foreignDismiss = $this->dismissNotification($app, $aliceNotification['id'], userId: 'bob');
		self::assertSame(404, $foreignDismiss->status);
		self::assertSame('not_found', $foreignDismiss->decodedBody()['error']['code']);

		$foreignClear = $this->clearNotifications($app, userId: 'bob');
		self::assertSame(200, $foreignClear->status);
		self::assertCount(1, $this->notifications($app, userId: 'alice')->decodedBody());
		self::assertSame(1, $this->unreadCount($app, userId: 'alice')->decodedBody()['count']);

		$missing = $this->dismissNotification($app, 'notification-missing', userId: 'alice');
		self::assertSame(404, $missing->status);
	}

	public function testUnreadCountSupportsMastodonLocalFiltersAndIsCapped(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$status = $this->createStatus($app, ['status' => 'count me'], userId: 'bob')->decodedBody();

		$this->followAccount($app, 'bob');
		$this->favourite($app, $status['id']);
		$this->favourite($app, $status['id'], userId: 'carol');

		self::assertSame(3, $this->unreadCount($app, userId: 'bob')->decodedBody()['count']);
		self::assertSame(1, $this->unreadCount($app, ['types' => ['follow']], userId: 'bob')->decodedBody()['count']);
		self::assertSame(1, $this->unreadCount($app, ['exclude_types' => ['favourite']], userId: 'bob')->decodedBody()['count']);
		self::assertSame(2, $this->unreadCount($app, ['account_id' => 'alice'], userId: 'bob')->decodedBody()['count']);
		self::assertSame(1, $this->unreadCount($app, ['limit' => '1'], userId: 'bob')->decodedBody()['count']);
		self::assertSame(3, $this->unreadCount($app, ['limit' => '0'], userId: 'bob')->decodedBody()['count']);
		self::assertSame(3, $this->unreadCount($app, ['limit' => '1001'], userId: 'bob')->decodedBody()['count']);
		self::assertSame(0, $this->unreadCount($app, ['types' => ['mention']], userId: 'bob')->decodedBody()['count']);
	}

	public function testNotificationDismissClearAndUnreadCountRequireAuthScopeAndEnabledApi(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$this->followAccount($app, 'bob');
		$id = $this->notifications($app, userId: 'bob')->decodedBody()[0]['id'];

		self::assertSame(401, $this->unreadCount($app, userId: null)->status);
		self::assertSame(401, $this->dismissNotification($app, $id, userId: null)->status);
		self::assertSame(401, $this->clearNotifications($app, userId: null)->status);

		self::assertSame(403, $this->unreadCount($app, scopes: ['read:statuses'], userId: 'bob')->status);
		self::assertSame(403, $this->dismissNotification($app, $id, scopes: ['read:notifications'], userId: 'bob')->status);
		self::assertSame(403, $this->clearNotifications($app, scopes: ['read:notifications'], userId: 'bob')->status);

		self::assertSame(200, $this->dismissNotification($app, $id, scopes: ['write'], userId: 'bob')->status);
		self::assertSame(200, $this->clearNotifications($app, scopes: ['write'], userId: 'bob')->status);

		$disabled = $this->app(enabled: false);
		self::assertSame(404, $this->unreadCount($disabled, userId: 'bob')->status);
		self::assertSame(404, $this->dismissNotification($disabled, $id, userId: 'bob')->status);
		self::assertSame(404, $this->clearNotifications($disabled, userId: 'bob')->status);
	}

	public function testNotificationStorageFailureKeepsThePrimaryWriteAndAnswers503(): void
	{
		$app = $this->app(
			actors: ['alice', 'bob'],
			notificationRepository: new FailingNotificationRepository(),
		);
		$status = $this->createStatus($app, ['status' => 'still favourited'], userId: 'bob')->decodedBody();

		$favourite = $this->favourite($app, $status['id']);
		self::assertSame(200, $favourite->status);
		self::assertTrue($favourite->decodedBody()['favourited']);

		$follow = $this->followAccount($app, 'bob');
		self::assertSame(200, $follow->status);
		self::assertTrue($follow->decodedBody()['following']);

		$notifications = $this->notifications($app, userId: 'bob');
		self::assertSame(503, $notifications->status);
		self::assertSame('notifications_unavailable', $notifications->decodedBody()['error']['code']);

		self::assertSame(503, $this->dismissNotification($app, 'notification-any', userId: 'bob')->status);
		self::assertSame(503, $this->clearNotifications($app, userId: 'bob')->status);
		$count = $this->unreadCount($app, userId: 'bob');
		self::assertSame(503, $count->status);
		self::assertSame('notifications_unavailable', $count->decodedBody()['error']['code']);
	}

	public function testNotificationsRequireAuthScopeAndAValidCursor(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, ['status' => 'cursor'], userId: 'bob')->decodedBody();
		$this->favourite($app, $status['id']);

		$anonymous = $this->notifications($app, userId: null);
		self::assertSame(401, $anonymous->status);
		self::assertSame('authentication_required', $anonymous->decodedBody()['error']['code']);

		$wrongScope = $this->notifications($app, scopes: ['read:statuses']);
		self::assertSame(403, $wrongScope->status);
		self::assertSame('insufficient_scope', $wrongScope->decodedBody()['error']['code']);

		$disabled = $this->app(enabled: false);
		$off = $this->notifications($disabled, userId: null);
		self::assertSame(404, $off->status);
		self::assertSame('mastodon_api_disabled', $off->decodedBody()['error']['code']);

		$missingCursor = $this->notifications($app, ['max_id' => 'notification-missing'], userId: 'bob');
		self::assertSame(404, $missingCursor->status);

		$combined = $this->notifications($app, [
			'max_id' => $this->notifications($app, userId: 'bob')->decodedBody()[0]['id'],
			'since_id' => $this->notifications($app, userId: 'bob')->decodedBody()[0]['id'],
		], userId: 'bob');
		self::assertSame(422, $combined->status);
	}

	public function testGroupedNotificationsGroupFavouritesAndFollowsInTheV2Shape(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$status = $this->createStatus($app, ['status' => 'grouped target'], userId: 'alice')->decodedBody();
		$this->favourite($app, $status['id'], 'favourite', userId: 'bob');
		$this->favourite($app, $status['id'], 'favourite', userId: 'carol');
		$this->followAccount($app, 'alice', userId: 'dave');

		// The v2 namespace replaces the trailing version segment of the
		// configured prefix rather than nesting under it.
		$v2Prefix = substr(MastodonApiConfig::DEFAULT_PREFIX, 0, -1) . '2';
		$response = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications',
			userId: 'alice',
			scopes: ['read:notifications'],
		));

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertArrayHasKey('accounts', $body);
		self::assertArrayHasKey('partial_accounts', $body);
		self::assertArrayHasKey('statuses', $body);
		self::assertArrayHasKey('notification_groups', $body);

		$groups = $body['notification_groups'];
		self::assertCount(2, $groups);

		$favourites = null;
		$follows = null;
		foreach ($groups as $group) {
			if ($group['type'] === 'favourite') {
				$favourites = $group;
			} else {
				$follows = $group;
			}
		}
		self::assertNotNull($favourites);
		self::assertNotNull($follows);

		self::assertSame(2, $favourites['notifications_count']);
		self::assertSame($status['id'], $favourites['status_id']);
		self::assertCount(2, $favourites['sample_account_ids']);
		self::assertStringStartsWith('favourite-' . $status['id'] . '-', $favourites['group_key']);
		self::assertSame($favourites['page_max_id'], $favourites['most_recent_notification_id']);

		self::assertSame(1, $follows['notifications_count']);
		self::assertSame('follow', $follows['type']);
		self::assertArrayNotHasKey('status_id', $follows);
		self::assertStringStartsWith('follow-', $follows['group_key']);

		self::assertCount(1, $body['statuses']);
		self::assertSame($status['id'], $body['statuses'][0]['id']);

		$accountIds = array_column($body['accounts'], 'id');
		sort($accountIds);
		self::assertSame(['bob', 'carol', 'dave'], $accountIds);
		self::assertSame([], $body['partial_accounts']);

		$partial = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications',
			query: ['expand_accounts' => 'partial_avatars'],
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $partial->status);
		$partialBody = $partial->decodedBody();
		// partial_avatars keeps the newest group's first actor in `accounts`
		// and moves the rest into `partial_accounts`.
		self::assertNotEmpty($partialBody['accounts']);
		self::assertNotEmpty($partialBody['partial_accounts']);
		$partialKeys = array_keys($partialBody['accounts'][0]);
		sort($partialKeys);
		self::assertSame(
			['acct', 'avatar', 'avatar_description', 'avatar_static', 'bot', 'id', 'locked', 'url'],
			$partialKeys,
		);
	}

	public function testGroupedUnreadCountCountsDistinctGroups(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$status = $this->createStatus($app, ['status' => 'counted target'], userId: 'alice')->decodedBody();
		$this->favourite($app, $status['id'], 'favourite', userId: 'bob');
		$this->favourite($app, $status['id'], 'favourite', userId: 'carol');
		$this->followAccount($app, 'alice', userId: 'dave');

		$v2Prefix = substr(MastodonApiConfig::DEFAULT_PREFIX, 0, -1) . '2';
		$count = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $count->status);
		// Two favourites on one post collapse into a single group next to
		// the follow group.
		self::assertSame(2, $count->decodedBody()['count']);

		// grouped_types restricts which types collapse; favourites stay
		// ungrouped and count individually.
		$followsOnly = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			query: ['grouped_types' => ['follow']],
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $followsOnly->status);
		self::assertSame(3, $followsOnly->decodedBody()['count']);

		// Dismissing one favourite keeps the group alive through the other.
		$notifications = $this->notifications($app, userId: 'alice')->decodedBody();
		$favouriteId = null;
		foreach ($notifications as $notification) {
			if ($notification['type'] === 'favourite') {
				$favouriteId = $notification['id'];
				break;
			}
		}
		$this->dismissNotification($app, $favouriteId, userId: 'alice');
		$after = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(2, $after->decodedBody()['count']);

		$anonymous = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			userId: null,
			scopes: [],
		));
		self::assertSame(401, $anonymous->status);
	}

	public function testGroupedNotificationShowDismissAndClearByGroupKey(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$status = $this->createStatus($app, ['status' => 'keyed target'], userId: 'alice')->decodedBody();
		$this->favourite($app, $status['id'], 'favourite', userId: 'bob');
		$this->favourite($app, $status['id'], 'favourite', userId: 'carol');
		$this->followAccount($app, 'alice', userId: 'dave');
		$this->createStatus($app, ['status' => 'hey @alice'], userId: 'bob');

		$v2Prefix = substr(MastodonApiConfig::DEFAULT_PREFIX, 0, -1) . '2';
		$index = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications',
			userId: 'alice',
			scopes: ['read:notifications'],
		))->decodedBody();

		$favouriteKey = null;
		$ungroupedKey = null;
		foreach ($index['notification_groups'] as $group) {
			if ($group['type'] === 'favourite') {
				$favouriteKey = $group['group_key'];
			} elseif ($group['type'] === 'mention') {
				$ungroupedKey = $group['group_key'];
			}
		}
		self::assertNotNull($favouriteKey);
		self::assertNotNull($ungroupedKey);
		self::assertStringStartsWith('ungrouped-', $ungroupedKey);

		$show = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/' . rawurlencode($favouriteKey),
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $show->status);
		$shown = $show->decodedBody();
		self::assertCount(1, $shown['notification_groups']);
		self::assertSame($favouriteKey, $shown['notification_groups'][0]['group_key']);
		self::assertSame(2, $shown['notification_groups'][0]['notifications_count']);
		self::assertCount(1, $shown['statuses']);

		$missing = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/' . rawurlencode('favourite-missing-1'),
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(404, $missing->status);

		// Another account's ungrouped key resolves to nothing.
		$foreign = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/' . rawurlencode($ungroupedKey),
			userId: 'bob',
			scopes: ['read:notifications'],
		));
		self::assertSame(404, $foreign->status);

		$dismiss = $app->handle(new Request(
			method: 'POST',
			path: $v2Prefix . '/notifications/' . rawurlencode($favouriteKey) . '/dismiss',
			userId: 'alice',
			scopes: ['write:notifications'],
		));
		self::assertSame(204, $dismiss->status);

		$afterDismiss = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			userId: 'alice',
			scopes: ['read:notifications'],
		))->decodedBody();
		// The favourite group collapsed away; follow and mention groups stay.
		self::assertSame(2, $afterDismiss['count']);
		$dismissedShow = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/' . rawurlencode($favouriteKey),
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(404, $dismissedShow->status);

		// An unknown key dismisses as a successful no-op.
		$noop = $app->handle(new Request(
			method: 'POST',
			path: $v2Prefix . '/notifications/' . rawurlencode('follow-0') . '/dismiss',
			userId: 'alice',
			scopes: ['write:notifications'],
		));
		self::assertSame(204, $noop->status);

		$clear = $app->handle(new Request(
			method: 'POST',
			path: $v2Prefix . '/notifications/clear',
			userId: 'alice',
			scopes: ['write:notifications'],
		));
		self::assertSame(200, $clear->status);
		$empty = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			userId: 'alice',
			scopes: ['read:notifications'],
		))->decodedBody();
		self::assertSame(0, $empty['count']);
	}

	public function testGroupedNotificationsRequireAuthAndScope(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$anonymous = $app->handle(new Request(
			method: 'GET',
			path: '/api/mastodon/v2/notifications',
			userId: null,
			scopes: [],
		));
		self::assertSame(401, $anonymous->status);

		$wrongScope = $app->handle(new Request(
			method: 'GET',
			path: '/api/mastodon/v2/notifications',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(403, $wrongScope->status);
	}

	public function testNotificationListsAndCountsFilterByAccountAndType(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$status = $this->createStatus($app, ['status' => 'filtered target'], userId: 'alice')->decodedBody();
		$this->favourite($app, $status['id'], 'favourite', userId: 'bob');
		$this->favourite($app, $status['id'], 'favourite', userId: 'carol');
		$this->followAccount($app, 'alice', userId: 'dave');

		// The v1 list narrows to one sender like the reference API.
		$bobsOnly = $this->notifications($app, ['account_id' => 'bob'], userId: 'alice');
		self::assertSame(200, $bobsOnly->status);
		self::assertCount(1, $bobsOnly->decodedBody());
		self::assertSame('bob', $bobsOnly->decodedBody()[0]['account']['id']);
		self::assertSame('favourite', $bobsOnly->decodedBody()[0]['type']);

		$unknownSender = $this->notifications($app, ['account_id' => 'nobody'], userId: 'alice');
		self::assertSame(200, $unknownSender->status);
		self::assertSame([], $unknownSender->decodedBody());

		$v2Prefix = substr(MastodonApiConfig::DEFAULT_PREFIX, 0, -1) . '2';

		// The v2 grouped index applies the same sender filter before grouping.
		$grouped = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications',
			query: ['account_id' => 'bob'],
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $grouped->status);
		$groupedBody = $grouped->decodedBody();
		self::assertCount(1, $groupedBody['notification_groups']);
		self::assertSame('favourite', $groupedBody['notification_groups'][0]['type']);
		self::assertSame(['bob'], array_column($groupedBody['accounts'], 'id'));

		// The grouped unread count honours account and type filters.
		$count = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			query: ['account_id' => 'dave'],
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $count->status);
		self::assertSame(1, $count->decodedBody()['count']);

		$favouritesOnly = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			query: ['types' => ['favourite']],
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $favouritesOnly->status);
		self::assertSame(1, $favouritesOnly->decodedBody()['count']);

		$withoutFollows = $app->handle(new Request(
			method: 'GET',
			path: $v2Prefix . '/notifications/unread_count',
			query: ['exclude_types' => ['follow']],
			userId: 'alice',
			scopes: ['read:notifications'],
		));
		self::assertSame(200, $withoutFollows->status);
		self::assertSame(1, $withoutFollows->decodedBody()['count']);
	}

	public function testFavouriteRequiresAuthAndWriteFavouritesScope(): void
	{
		$favourites = new InMemoryFavouriteRepository();
		$app = $this->app(favourites: $favourites);
		$status = $this->createStatus($app, ['status' => 'scope me'])->decodedBody();

		$anonymous = $this->favourite($app, $status['id'], userId: null);
		self::assertSame(401, $anonymous->status);
		self::assertSame('authentication_required', $anonymous->decodedBody()['error']['code']);

		$wrongScope = $this->favourite($app, $status['id'], scopes: ['write:statuses']);
		self::assertSame(403, $wrongScope->status);
		self::assertSame('insufficient_scope', $wrongScope->decodedBody()['error']['code']);
		self::assertSame(0, $favourites->countForPost($status['id']));

		$parentScope = $this->favourite($app, $status['id'], scopes: ['write']);
		self::assertSame(200, $parentScope->status);
		self::assertSame(1, $favourites->countForPost($status['id']));
	}

	public function testFavouriteRejectsAStatusTheLocalCallerCannotSee(): void
	{
		$favourites = new InMemoryFavouriteRepository();
		$app = $this->app(favourites: $favourites, actors: ['alice', 'bob']);
		$status = $this->createStatus($app, [
			'status' => 'followers only',
			'visibility' => 'private',
		])->decodedBody();

		$response = $this->favourite($app, $status['id'], userId: 'bob');

		self::assertSame(404, $response->status);
		self::assertSame('not_found', $response->decodedBody()['error']['code']);
		self::assertSame(0, $favourites->countForPost($status['id']));
	}

	public function testFavouriteIsDisabledBeforeAuthAndRejectsMissingOrDeletedStatuses(): void
	{
		$disabled = $this->app(enabled: false);
		$response = $this->favourite($disabled, 'anything', userId: null);
		self::assertSame(404, $response->status);
		self::assertSame('mastodon_api_disabled', $response->decodedBody()['error']['code']);

		$app = $this->app();
		$missing = $this->favourite($app, 'does-not-exist');
		self::assertSame(404, $missing->status);
		self::assertSame('not_found', $missing->decodedBody()['error']['code']);

		$status = $this->createStatus($app, ['status' => 'delete me'])->decodedBody();
		$deleted = $app->handle(new Request(
			method: 'DELETE',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'alice',
			scopes: ['write:statuses'],
		));
		self::assertSame(204, $deleted->status);
		self::assertSame(404, $this->favourite($app, $status['id'])->status);
	}

	public function testBookmarkAndUnbookmarkArePrivateIdempotentAndPaged(): void
	{
		$bookmarks = new InMemoryBookmarkRepository();
		$app = $this->app(actors: ['alice', 'bob'], bookmarks: $bookmarks);
		$first = $this->createStatus($app, ['status' => 'bookmark one'], userId: 'bob')->decodedBody();
		$this->clock->advance(1);
		$second = $this->createStatus($app, ['status' => 'bookmark two'], userId: 'bob')->decodedBody();
		$this->clock->advance(1);

		$stored = $this->bookmark($app, $first['id']);
		self::assertSame(200, $stored->status);
		self::assertTrue($stored->decodedBody()['bookmarked']);
		self::assertSame(0, $stored->decodedBody()['favourites_count']);
		self::assertSame(0, $stored->decodedBody()['reblogs_count']);

		$again = $this->bookmark($app, $first['id']);
		self::assertSame(200, $again->status);
		self::assertTrue($again->decodedBody()['bookmarked']);
		self::assertTrue($bookmarks->exists('alice', $first['id']));

		$this->clock->advance(1);
		$this->bookmark($app, $second['id']);
		self::assertTrue($bookmarks->exists('alice', $second['id']));

		$list = $this->bookmarks($app);
		self::assertSame(200, $list->status);
		self::assertCount(2, $list->decodedBody());
		self::assertSame([$second['id'], $first['id']], array_column($list->decodedBody(), 'id'));
		self::assertTrue($list->decodedBody()[0]['bookmarked']);
		self::assertTrue($list->decodedBody()[1]['bookmarked']);
		self::assertStringContainsString('limit=20&max_id=', (string) $list->header('Link'));

		$page = $this->bookmarks($app, ['limit' => '1']);
		self::assertCount(1, $page->decodedBody());
		self::assertSame($second['id'], $page->decodedBody()[0]['id']);
		self::assertStringContainsString('max_id=' . $second['id'], (string) $page->header('Link'));

		$next = $this->bookmarks($app, ['limit' => '1', 'max_id' => $second['id']]);
		self::assertCount(1, $next->decodedBody());
		self::assertSame($first['id'], $next->decodedBody()[0]['id']);

		$newer = $this->bookmarks($app, ['since_id' => $first['id']]);
		self::assertCount(1, $newer->decodedBody());
		self::assertSame($second['id'], $newer->decodedBody()[0]['id']);

		$ownerView = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $first['id'],
			userId: 'alice',
		));
		self::assertTrue($ownerView->decodedBody()['bookmarked']);

		$otherView = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $first['id'],
			userId: 'bob',
		));
		self::assertFalse($otherView->decodedBody()['bookmarked']);
		self::assertSame([], $this->bookmarks($app, userId: 'bob')->decodedBody());

		// A bookmark is private and never creates a notification for the author.
		self::assertSame([], $this->notifications($app, userId: 'bob')->decodedBody());

		$removed = $this->bookmark($app, $first['id'], 'unbookmark');
		self::assertSame(200, $removed->status);
		self::assertFalse($removed->decodedBody()['bookmarked']);
		self::assertFalse($bookmarks->exists('alice', $first['id']));
		self::assertSame([$second['id']], array_column($this->bookmarks($app)->decodedBody(), 'id'));

		$removedAgain = $this->bookmark($app, $first['id'], 'unbookmark');
		self::assertSame(200, $removedAgain->status);
		self::assertFalse($removedAgain->decodedBody()['bookmarked']);

		// A bookmark survives the post becoming invisible, but is omitted from
		// the owner's list rather than leaking a deleted post.
		$this->bookmark($app, $first['id']);
		$deleted = $app->handle(new Request(
			method: 'DELETE',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $first['id'],
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(204, $deleted->status);
		self::assertSame([$second['id']], array_column($this->bookmarks($app)->decodedBody(), 'id'));
	}

	public function testBookmarkRequiresAuthScopeAndEnabledApiAndRejectsInvisibleStatuses(): void
	{
		$bookmarks = new InMemoryBookmarkRepository();
		$app = $this->app(actors: ['alice', 'bob'], bookmarks: $bookmarks);
		$status = $this->createStatus($app, ['status' => 'bookmark scope'])->decodedBody();

		self::assertSame(401, $this->bookmark($app, $status['id'], userId: null)->status);
		self::assertSame(403, $this->bookmark($app, $status['id'], scopes: ['write:favourites'])->status);
		self::assertFalse($bookmarks->exists('alice', $status['id']));

		$parentScope = $this->bookmark($app, $status['id'], scopes: ['write']);
		self::assertSame(200, $parentScope->status);
		self::assertTrue($bookmarks->exists('alice', $status['id']));

		self::assertSame(401, $this->bookmarks($app, userId: null)->status);
		self::assertSame(403, $this->bookmarks($app, scopes: ['read:favourites'])->status);
		self::assertSame(200, $this->bookmarks($app, scopes: ['read'])->status);

		$private = $this->createStatus($app, [
			'status' => 'followers only',
			'visibility' => 'private',
		])->decodedBody();
		$invisible = $this->bookmark($app, $private['id'], userId: 'bob');
		self::assertSame(404, $invisible->status);
		self::assertFalse($bookmarks->exists('bob', $private['id']));

		$missing = $this->bookmark($app, 'does-not-exist');
		self::assertSame(404, $missing->status);

		$missingCursor = $this->bookmarks($app, ['max_id' => 'does-not-exist']);
		self::assertSame(404, $missingCursor->status);
		self::assertSame('not_found', $missingCursor->decodedBody()['error']['code']);

		$combined = $this->bookmarks($app, [
			'max_id' => $status['id'],
			'since_id' => $status['id'],
		]);
		self::assertSame(422, $combined->status);

		$disabled = $this->app(enabled: false);
		self::assertSame(404, $this->bookmark($disabled, 'anything', userId: null)->status);
		self::assertSame(404, $this->bookmarks($disabled, userId: null)->status);
	}

	public function testMuteUnmuteAndMuteListArePrivateIdempotentAndPaged(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);

		$muted = $this->muteAccount($app, 'bob', fields: [
			'notifications' => '1',
			'duration' => '3600',
		]);
		self::assertSame(200, $muted->status);
		self::assertSame('bob', $muted->decodedBody()['id']);
		self::assertTrue($muted->decodedBody()['muting']);
		self::assertTrue($muted->decodedBody()['muting_notifications']);
		self::assertFalse($muted->decodedBody()['following']);

		$repeated = $this->muteAccount($app, 'bob', fields: ['notifications' => '0']);
		self::assertSame(200, $repeated->status);
		self::assertTrue($repeated->decodedBody()['muting']);
		self::assertFalse($repeated->decodedBody()['muting_notifications']);

		$relationship = $this->relationships($app, ['bob']);
		self::assertTrue($relationship->decodedBody()[0]['muting']);
		self::assertFalse($relationship->decodedBody()[0]['muting_notifications']);

		self::assertSame(['bob'], array_column($this->mutes($app)->decodedBody(), 'id'));

		$this->muteAccount($app, 'carol');
		self::assertSame(
			['carol', 'bob'],
			array_column($this->mutes($app)->decodedBody(), 'id'),
		);
		self::assertSame(
			[],
			$this->mutes($app, userId: 'bob')->decodedBody(),
		);

		$firstPage = $this->mutes($app, ['limit' => '1']);
		self::assertSame(['carol'], array_column($firstPage->decodedBody(), 'id'));
		self::assertStringContainsString('limit=1&max_id=carol', (string) $firstPage->header('Link'));

		$secondPage = $this->mutes($app, [
			'limit' => '1',
			'max_id' => 'carol',
		]);
		self::assertSame(['bob'], array_column($secondPage->decodedBody(), 'id'));

		$combined = $this->mutes($app, [
			'max_id' => 'carol',
			'since_id' => 'bob',
		]);
		self::assertSame(422, $combined->status);

		$unknownCursor = $this->mutes($app, ['max_id' => 'ghost']);
		self::assertSame(404, $unknownCursor->status);

		$unmuted = $this->muteAccount($app, 'bob', 'unmute');
		self::assertSame(200, $unmuted->status);
		self::assertFalse($unmuted->decodedBody()['muting']);
		self::assertFalse($unmuted->decodedBody()['muting_notifications']);
		self::assertSame(['carol'], array_column($this->mutes($app)->decodedBody(), 'id'));

		$repeatedUnmute = $this->muteAccount($app, 'bob', 'unmute');
		self::assertSame(200, $repeatedUnmute->status);
		self::assertFalse($repeatedUnmute->decodedBody()['muting']);
	}

	public function testBlockUnblockAndBlockListArePrivateIdempotentAndPaged(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);

		$blocked = $this->blockAccount($app, 'bob');
		self::assertSame(200, $blocked->status, (string) json_encode($blocked->decodedBody()));
		self::assertSame('bob', $blocked->decodedBody()['id']);
		self::assertTrue($blocked->decodedBody()['blocking']);
		self::assertFalse($blocked->decodedBody()['blocked_by']);

		$repeated = $this->blockAccount($app, 'bob');
		self::assertSame(200, $repeated->status);
		self::assertTrue($repeated->decodedBody()['blocking']);

		self::assertTrue($this->relationships($app, ['bob'])->decodedBody()[0]['blocking']);

		self::assertSame(['bob'], array_column($this->blocks($app)->decodedBody(), 'id'));
		self::assertSame([], $this->blocks($app, userId: 'bob')->decodedBody());

		// A remote actor blocks under its actor URL and lists under the same id.
		$remote = 'https://remote.example/users/dave';
		$remoteBlocked = $this->blockAccount($app, $remote);
		self::assertSame(200, $remoteBlocked->status);
		self::assertSame($remote, $remoteBlocked->decodedBody()['id']);
		self::assertTrue($remoteBlocked->decodedBody()['blocking']);

		$this->blockAccount($app, 'carol');
		// Same-second blocks order by actor id descending; the local actor
		// URLs sort ahead of the remote one.
		self::assertSame(
			['carol', 'bob', $remote],
			array_column($this->blocks($app)->decodedBody(), 'id'),
		);

		$firstPage = $this->blocks($app, ['limit' => '1']);
		self::assertSame(['carol'], array_column($firstPage->decodedBody(), 'id'));
		self::assertStringContainsString('limit=1&max_id=carol', (string) $firstPage->header('Link'));

		$secondPage = $this->blocks($app, [
			'limit' => '1',
			'max_id' => 'carol',
		]);
		self::assertSame(['bob'], array_column($secondPage->decodedBody(), 'id'));

		$remotePage = $this->blocks($app, [
			'limit' => '1',
			'max_id' => 'bob',
		]);
		self::assertSame([$remote], array_column($remotePage->decodedBody(), 'id'));

		$combined = $this->blocks($app, [
			'max_id' => 'carol',
			'since_id' => 'bob',
		]);
		self::assertSame(422, $combined->status);

		$unknownCursor = $this->blocks($app, ['max_id' => 'ghost']);
		self::assertSame(404, $unknownCursor->status);

		$unblocked = $this->blockAccount($app, 'bob', 'unblock');
		self::assertSame(200, $unblocked->status);
		self::assertFalse($unblocked->decodedBody()['blocking']);
		self::assertSame(
			['carol', $remote],
			array_column($this->blocks($app)->decodedBody(), 'id'),
		);

		$repeatedUnblock = $this->blockAccount($app, 'bob', 'unblock');
		self::assertSame(200, $repeatedUnblock->status);
		self::assertFalse($repeatedUnblock->decodedBody()['blocking']);

		self::assertSame(422, $this->blockAccount($app, 'alice')->status);
		self::assertSame(404, $this->blockAccount($app, 'ghost')->status);

		$noScope = $this->blockAccount($app, 'carol', scopes: ['read:blocks']);
		self::assertSame(403, $noScope->status);
		$noReadScope = $this->blocks($app, scopes: ['write:blocks']);
		self::assertSame(403, $noReadScope->status);

		$disabled = $this->app(enabled: false, actors: ['alice', 'bob', 'carol']);
		self::assertSame(404, $this->blockAccount($disabled, 'bob')->status);
		self::assertSame(404, $this->blocks($disabled)->status);
	}

	public function testBlockHidesRemoteAccountStatusesUntilUnblocked(): void
	{
		$bob = 'https://remote.example/users/bob';
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/bob-1',
			objectId: 'https://remote.example/notes/bob-1',
			actorId: $bob,
			kind: RemotePostKind::Post,
			content: 'bob public',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $bob,
			audience: Visibility::Public,
		));
		$app = $this->app(
			actors: ['alice', 'bob'],
			remotePostRepository: $remotePosts,
		);

		$statuses = static function () use ($app, $bob): array {
			$response = $app->handle(new Request(
				method: 'GET',
				path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/' . rawurlencode($bob) . '/statuses',
				userId: 'alice',
				scopes: ['read:statuses'],
			));
			self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));

			return $response->decodedBody();
		};

		self::assertSame(
			['https://remote.example/notes/bob-1'],
			array_column($statuses(), 'id'),
		);

		$this->blockAccount($app, $bob);
		self::assertSame([], $statuses());

		$this->blockAccount($app, $bob, 'unblock');
		self::assertSame(
			['https://remote.example/notes/bob-1'],
			array_column($statuses(), 'id'),
		);
	}

	public function testRemoteAccountStatusesHonorAudienceFollowsBoostsAndCursors(): void
	{
		$bob = 'https://remote.example/users/bob';
		$carol = 'https://remote.example/users/carol';
		$dave = 'https://remote.example/users/dave';

		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $bob,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));

		$remotePosts = new InMemoryRemotePostRepository();
		$at = fn (int $seconds): \DateTimeImmutable => $this->clock->now()->modify("+{$seconds} seconds");
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/carol-note',
			objectId: 'https://remote.example/notes/carol-note',
			actorId: $carol,
			kind: RemotePostKind::Post,
			content: 'carol public',
			contentWarning: null,
			publishedAt: $at(0),
			objectAuthorId: $carol,
			audience: Visibility::Public,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/carol-followers',
			objectId: 'https://remote.example/notes/carol-followers',
			actorId: $carol,
			kind: RemotePostKind::Post,
			content: 'carol followers only',
			contentWarning: null,
			publishedAt: $at(-1),
			objectAuthorId: $carol,
			audience: Visibility::Followers,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/bob-direct',
			objectId: 'https://remote.example/notes/bob-direct',
			actorId: $bob,
			kind: RemotePostKind::Post,
			content: 'bob direct',
			contentWarning: null,
			publishedAt: $at(1),
			objectAuthorId: $bob,
			audience: Visibility::Direct,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/bob-followers',
			objectId: 'https://remote.example/notes/bob-followers',
			actorId: $bob,
			kind: RemotePostKind::Post,
			content: 'bob followers only',
			contentWarning: null,
			publishedAt: $at(2),
			objectAuthorId: $bob,
			audience: Visibility::Followers,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/bob-public',
			objectId: 'https://remote.example/notes/bob-public',
			actorId: $bob,
			kind: RemotePostKind::Post,
			content: 'bob public',
			contentWarning: null,
			publishedAt: $at(3),
			objectAuthorId: $bob,
			audience: Visibility::Public,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/bob-boost',
			objectId: 'https://remote.example/notes/carol-note',
			actorId: $bob,
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: $at(4),
			objectAuthorId: $carol,
			audience: Visibility::Public,
		));
		// Dave's post exists only so a foreign boost target resolves; it is
		// never part of Bob's or Carol's own timelines.
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/dave-note',
			objectId: 'https://remote.example/notes/dave-note',
			actorId: $dave,
			kind: RemotePostKind::Post,
			content: 'dave public',
			contentWarning: null,
			publishedAt: $at(5),
			objectAuthorId: $dave,
			audience: Visibility::Public,
		));

		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$request = static function (string $actor, array $query = []) use ($app): Response {
			return $app->handle(new Request(
				method: 'GET',
				path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/' . rawurlencode($actor) . '/statuses',
				query: $query,
				userId: 'alice',
				scopes: ['read:statuses'],
			));
		};

		// Alice follows Bob, so his followers-only post shows; the direct post
		// never does. The boost of Carol's public note rides along newest.
		$bobStatuses = $request($bob);
		self::assertSame(200, $bobStatuses->status);
		self::assertSame(
			[
				'https://remote.example/activities/bob-boost',
				'https://remote.example/notes/bob-public',
				'https://remote.example/notes/bob-followers',
			],
			array_column($bobStatuses->decodedBody(), 'id'),
		);
		$boost = $bobStatuses->decodedBody()[0];
		self::assertNotNull($boost['reblog']);
		self::assertSame('https://remote.example/notes/carol-note', $boost['reblog']['id']);
		self::assertSame($bob, $boost['account']['id']);

		// Carol is not followed: her public post shows, the followers-only one
		// does not, and Bob's boost of her note is not Carol's own row.
		$carolStatuses = $request($carol);
		self::assertSame(200, $carolStatuses->status);
		self::assertSame(
			['https://remote.example/notes/carol-note'],
			array_column($carolStatuses->decodedBody(), 'id'),
		);

		// A signed-in viewer who follows nobody sees only the openly
		// addressed rows: Bob's public post and his boost of Carol's public
		// note; the followers-only post stays hidden.
		$unfollowed = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/' . rawurlencode($bob) . '/statuses',
			userId: 'mallory',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $unfollowed->status);
		self::assertSame(
			[
				'https://remote.example/activities/bob-boost',
				'https://remote.example/notes/bob-public',
			],
			array_column($unfollowed->decodedBody(), 'id'),
		);

		$firstPage = $request($bob, ['limit' => '1']);
		self::assertSame('https://remote.example/activities/bob-boost', $firstPage->decodedBody()[0]['id']);
		self::assertStringContainsString(
			'max_id=' . rawurlencode('https://remote.example/activities/bob-boost'),
			(string) $firstPage->header('Link'),
		);

		$secondPage = $request($bob, [
			'limit' => '1',
			'max_id' => 'https://remote.example/activities/bob-boost',
		]);
		self::assertSame('https://remote.example/notes/bob-public', $secondPage->decodedBody()[0]['id']);

		$sincePage = $request($bob, [
			'since_id' => 'https://remote.example/notes/bob-followers',
		]);
		self::assertSame(
			[
				'https://remote.example/activities/bob-boost',
				'https://remote.example/notes/bob-public',
			],
			array_column($sincePage->decodedBody(), 'id'),
		);

		$unknownCursor = $request($bob, ['max_id' => 'https://remote.example/notes/missing']);
		self::assertSame(404, $unknownCursor->status);

		// A cursor that belongs to a different actor's timeline is not found.
		$foreignCursor = $request($bob, ['max_id' => 'https://remote.example/notes/carol-note']);
		self::assertSame(404, $foreignCursor->status);
	}

	public function testUpdateCredentialsWritesTheProfileAndReturnsTheAccount(): void
	{
		$profiles = new InMemoryLocalActorProfileProvider([
			'alice' => new LocalActorProfile(
				'alice',
				'Alice Example',
				'A public bio',
				'https://social.example/alice.png',
				'https://social.example/header.png',
				[],
				[],
				false,
				false,
				$this->clock->now(),
			),
		]);
		$app = $this->app(actors: ['alice'], localProfiles: $profiles);

		$updated = $this->updateCredentials($app, [
			'display_name' => 'Alice Cooper',
			'note' => '<p>A <b>new</b> bio</p>',
		]);
		self::assertSame(200, $updated->status, (string) json_encode($updated->decodedBody()));
		self::assertSame('Alice Cooper', $updated->decodedBody()['display_name']);
		self::assertSame('A new bio', strip_tags($updated->decodedBody()['note']));
		self::assertSame('https://social.example/alice.png', $updated->decodedBody()['avatar']);

		$shown = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice',
			userId: 'alice',
			scopes: ['read:accounts'],
		));
		self::assertSame('Alice Cooper', $shown->decodedBody()['display_name']);
		self::assertSame('A new bio', strip_tags($shown->decodedBody()['note']));

		// An empty display name keeps the current one rather than blanking it.
		$blank = $this->updateCredentials($app, ['display_name' => '   ']);
		self::assertSame(200, $blank->status);
		self::assertSame('Alice Cooper', $blank->decodedBody()['display_name']);

		// Media ids must belong to the caller and be images.
		$missing = $this->updateCredentials($app, ['avatar' => 'missing']);
		self::assertSame(404, $missing->status);

		$wrongType = $this->updateCredentials($app, ['note' => ['not', 'a', 'string']]);
		self::assertSame(422, $wrongType->status);

		$noScope = $this->updateCredentials($app, ['display_name' => 'x'], scopes: ['read:accounts']);
		self::assertSame(403, $noScope->status);

		// Without a profile writer the route answers an honest 503.
		$unconfigured = $this->app(actors: ['alice']);
		$unconfiguredResponse = $this->updateCredentials($unconfigured, ['display_name' => 'x']);
		self::assertSame(503, $unconfiguredResponse->status);
		self::assertSame('profile_writes_not_configured', $unconfiguredResponse->decodedBody()['error']['code']);
	}

	public function testUpdateCredentialsSetsAvatarAndHeaderFromOwnedMedia(): void
	{
		$profiles = new InMemoryLocalActorProfileProvider();
		$app = $this->app(actors: ['alice'], localProfiles: $profiles);

		$uploaded = $this->upload($app, $this->png());
		self::assertSame(200, $uploaded->status, (string) json_encode($uploaded->decodedBody()));
		$mediaId = $uploaded->decodedBody()['id'];

		$updated = $this->updateCredentials($app, [
			'avatar' => $mediaId,
			'header' => $mediaId,
		]);
		self::assertSame(200, $updated->status, (string) json_encode($updated->decodedBody()));
		$avatar = $updated->decodedBody()['avatar'];
		self::assertNotSame('', $avatar);
		self::assertSame($avatar, $updated->decodedBody()['header']);
	}

	public function testMuteHidesHomeTimelineAndNotificationsUntilUnmute(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$bobStatus = $this->createStatus($app, ['status' => 'from bob'], userId: 'bob')->decodedBody();
		$aliceStatus = $this->createStatus($app, ['status' => 'notify me'])->decodedBody();

		$this->followAccount($app, 'bob');
		$before = array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id');
		self::assertContains($bobStatus['id'], $before);
		self::assertContains($aliceStatus['id'], $before);

		$this->muteAccount($app, 'bob', fields: ['notifications' => 'true']);

		$hidden = array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id');
		self::assertNotContains($bobStatus['id'], $hidden);
		self::assertContains($aliceStatus['id'], $hidden);

		$shown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $bobStatus['id'],
			userId: 'alice',
		));
		self::assertTrue($shown->decodedBody()['muted']);

		$this->favourite($app, $aliceStatus['id'], userId: 'bob');
		self::assertSame([], $this->notifications($app)->decodedBody());
		self::assertSame(0, $this->unreadCount($app)->decodedBody()['count']);

		$this->muteAccount($app, 'bob', 'unmute');
		$secondAliceStatus = $this->createStatus($app, ['status' => 'notify me again'])->decodedBody();
		$this->favourite($app, $secondAliceStatus['id'], userId: 'bob');

		// The event recorded while muted was hidden, not deleted; unmuting
		// makes it visible together with the new one.
		self::assertCount(2, $this->notifications($app)->decodedBody());
		self::assertSame(2, $this->unreadCount($app)->decodedBody()['count']);
		$restored = array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id');
		self::assertContains($bobStatus['id'], $restored);
		self::assertContains($secondAliceStatus['id'], $restored);
	}

	public function testAMutedLocalAuthorDoesNotConsumeTheHomeTimelineLimit(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$this->createStatus($app, ['status' => 'older from bob'], userId: 'bob');
		$this->clock->advance(1);
		$carolStatus = $this->createStatus($app, ['status' => 'newer from carol'], userId: 'carol')->decodedBody();

		$this->followAccount($app, 'bob');
		$this->followAccount($app, 'carol');
		$this->muteAccount($app, 'bob');

		$home = $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			query: ['limit' => '1'],
			userId: 'alice',
		));
		self::assertSame(200, $home->status);
		self::assertSame([$carolStatus['id']], array_column($home->decodedBody()['posts'], 'id'));
	}

	public function testAnExpiredMuteNoLongerHidesTimelineOrNotifications(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$bobStatus = $this->createStatus($app, ['status' => 'temporary'], userId: 'bob')->decodedBody();
		$this->followAccount($app, 'bob');

		$this->muteAccount($app, 'bob', fields: [
			'notifications' => '1',
			'duration' => '1',
		]);
		self::assertSame([], $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts']);

		$this->clock->advance(1);

		self::assertSame([$bobStatus['id']], array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id'));
		self::assertSame([], $this->mutes($app)->decodedBody());

		$shown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $bobStatus['id'],
			userId: 'alice',
		));
		self::assertFalse($shown->decodedBody()['muted']);
	}

	public function testARemoteActorCanBeMutedAndAppearsInTheMuteList(): void
	{
		$app = $this->app(actors: ['alice']);
		$remote = 'https://remote.example/users/bob';

		$muted = $this->muteAccount($app, $remote);
		self::assertSame(200, $muted->status);
		self::assertSame($remote, $muted->decodedBody()['id']);
		self::assertTrue($muted->decodedBody()['muting']);

		$list = $this->mutes($app)->decodedBody();
		self::assertCount(1, $list);
		self::assertSame($remote, $list[0]['id']);
		self::assertSame('bob@remote.example', $list[0]['acct']);

		$unmuted = $this->muteAccount($app, $remote, 'unmute');
		self::assertFalse($unmuted->decodedBody()['muting']);
		self::assertSame([], $this->mutes($app)->decodedBody());
	}

	public function testMuteRejectsSelfUnknownTargetsAndInvalidSettings(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);

		self::assertSame(422, $this->muteAccount($app, 'alice')->status);
		self::assertSame(404, $this->muteAccount($app, 'ghost')->status);
		self::assertSame(404, $this->muteAccount($app, 'https://')->status);

		foreach (['abc', '-1', (string) (MuteService::MAX_DURATION_SECONDS + 1)] as $duration) {
			$response = $this->muteAccount($app, 'bob', fields: ['duration' => $duration]);
			self::assertSame(422, $response->status);
		}

		$badNotifications = $this->muteAccount($app, 'bob', fields: ['notifications' => 'maybe']);
		self::assertSame(422, $badNotifications->status);

		self::assertSame(401, $this->muteAccount($app, 'bob', userId: null)->status);
		self::assertSame(403, $this->muteAccount($app, 'bob', scopes: ['read:mutes'])->status);
		self::assertSame(403, $this->mutes($app, scopes: ['write:mutes'])->status);

		$disabled = $this->app(enabled: false, actors: ['alice', 'bob']);
		self::assertSame(404, $this->muteAccount($disabled, 'bob')->status);
		self::assertSame(404, $this->mutes($disabled)->status);
	}

	public function testListsCanBeCreatedReadUpdatedAndDeleted(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);

		$created = $this->listRequest($app, 'POST', '/lists', [
			'title' => '  Friends  ',
			'replies_policy' => 'list',
			'exclusive' => 'true',
		], scopes: ['write:lists']);
		self::assertSame(200, $created->status);
		$list = $created->decodedBody();
		self::assertSame('Friends', $list['title']);
		self::assertSame('list', $list['replies_policy']);
		self::assertTrue($list['exclusive']);
		self::assertNotSame('', $list['id']);

		$defaults = $this->listRequest($app, 'POST', '/lists', [
			'title' => 'Later',
		], scopes: ['write:lists'])->decodedBody();
		self::assertSame('followed', $defaults['replies_policy']);
		self::assertFalse($defaults['exclusive']);

		$all = $this->listRequest($app, 'GET', '/lists');
		self::assertSame(200, $all->status);
		self::assertCount(2, $all->decodedBody());
		self::assertContains($list['id'], array_column($all->decodedBody(), 'id'));

		$show = $this->listRequest($app, 'GET', '/lists/' . $list['id']);
		self::assertSame(200, $show->status);
		self::assertSame('Friends', $show->decodedBody()['title']);

		$updated = $this->listRequest($app, 'PUT', '/lists/' . $list['id'], [
			'title' => 'Close friends',
			'replies_policy' => 'none',
			'exclusive' => '0',
		], scopes: ['write:lists']);
		self::assertSame(200, $updated->status);
		self::assertSame('Close friends', $updated->decodedBody()['title']);
		self::assertSame('none', $updated->decodedBody()['replies_policy']);
		self::assertFalse($updated->decodedBody()['exclusive']);

		$added = $this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob', 'carol', 'bob'],
		], scopes: ['write:lists']);
		self::assertSame(200, $added->status);

		$accounts = $this->listRequest($app, 'GET', '/lists/' . $list['id'] . '/accounts', query: ['limit' => '1']);
		self::assertSame(200, $accounts->status);
		self::assertCount(1, $accounts->decodedBody());
		self::assertSame('carol', $accounts->decodedBody()[0]['id']);
		self::assertStringContainsString('max_id=carol', $accounts->headers['Link']);

		$next = $this->listRequest($app, 'GET', '/lists/' . $list['id'] . '/accounts', query: [
			'limit' => '1',
			'max_id' => 'carol',
		]);
		self::assertSame(200, $next->status);
		self::assertSame('bob', $next->decodedBody()[0]['id']);

		$removed = $this->listRequest($app, 'DELETE', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob'],
		], scopes: ['write:lists']);
		self::assertSame(200, $removed->status);
		self::assertSame(
			['carol'],
			array_column($this->listRequest($app, 'GET', '/lists/' . $list['id'] . '/accounts')->decodedBody(), 'id'),
		);

		self::assertSame(404, $this->listRequest($app, 'GET', '/lists/' . $list['id'], userId: 'bob')->status);
		self::assertSame(404, $this->listRequest($app, 'PUT', '/lists/' . $list['id'], [
			'title' => 'Stolen',
		], scopes: ['write:lists'], userId: 'bob')->status);

		$deleted = $this->listRequest($app, 'DELETE', '/lists/' . $list['id'], scopes: ['write:lists']);
		self::assertSame(200, $deleted->status);
		self::assertSame([], $deleted->decodedBody());
		self::assertSame(404, $this->listRequest($app, 'GET', '/lists/' . $list['id'])->status);
	}

	public function testListTimelinePagesMembersAndAppliesRepliesVisibilityAndMutes(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$bobRoot = $this->createStatus($app, ['status' => 'bob root'], userId: 'bob')->decodedBody();
		$this->clock->advance(1);
		$carolReply = $this->createStatus($app, [
			'status' => 'carol replies to bob',
			'in_reply_to_id' => $bobRoot['id'],
		], userId: 'carol')->decodedBody();
		$this->clock->advance(1);
		$bobFollowers = $this->createStatus($app, [
			'status' => 'bob followers only',
			'visibility' => 'private',
		], userId: 'bob')->decodedBody();
		$this->clock->advance(1);
		$carolFollowers = $this->createStatus($app, [
			'status' => 'carol followers only',
			'visibility' => 'private',
		], userId: 'carol')->decodedBody();
		$this->clock->advance(1);
		$daveRoot = $this->createStatus($app, ['status' => 'dave root'], userId: 'dave')->decodedBody();
		$this->clock->advance(1);
		$bobToDave = $this->createStatus($app, [
			'status' => 'bob replies to dave',
			'in_reply_to_id' => $daveRoot['id'],
		], userId: 'bob')->decodedBody();
		$this->clock->advance(1);
		$carolPublic = $this->createStatus($app, ['status' => 'carol public'], userId: 'carol')->decodedBody();

		$this->followAccount($app, 'bob');
		$list = $this->listRequest($app, 'POST', '/lists', ['title' => 'Friends'], scopes: ['write:lists'])->decodedBody();
		$this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob', 'carol'],
		], scopes: ['write:lists']);

		$timeline = $this->listRequest($app, 'GET', '/timelines/list/' . $list['id']);
		self::assertSame(200, $timeline->status);
		$ids = array_column($timeline->decodedBody(), 'id');
		self::assertContains($bobRoot['id'], $ids);
		self::assertContains($carolReply['id'], $ids);
		self::assertContains($bobFollowers['id'], $ids);
		self::assertNotContains($carolFollowers['id'], $ids, 'A followers-only post from an unfollowed member must stay hidden.');
		self::assertNotContains($daveRoot['id'], $ids);
		self::assertNotContains($bobToDave['id'], $ids);

		$this->listRequest($app, 'PUT', '/lists/' . $list['id'], [
			'replies_policy' => 'list',
		], scopes: ['write:lists']);
		$ids = array_column($this->listRequest($app, 'GET', '/timelines/list/' . $list['id'])->decodedBody(), 'id');
		self::assertContains($carolReply['id'], $ids);
		self::assertNotContains($bobToDave['id'], $ids);

		$this->listRequest($app, 'PUT', '/lists/' . $list['id'], [
			'replies_policy' => 'none',
		], scopes: ['write:lists']);
		$ids = array_column($this->listRequest($app, 'GET', '/timelines/list/' . $list['id'])->decodedBody(), 'id');
		self::assertContains($bobRoot['id'], $ids);
		self::assertContains($bobFollowers['id'], $ids);
		self::assertNotContains($carolReply['id'], $ids);

		$this->muteAccount($app, 'bob');
		$ids = array_column($this->listRequest($app, 'GET', '/timelines/list/' . $list['id'])->decodedBody(), 'id');
		self::assertNotContains($bobRoot['id'], $ids);
		self::assertNotContains($bobFollowers['id'], $ids);
		self::assertContains($carolPublic['id'], $ids, 'Muting bob must not hide carol.');
		self::assertNotContains($carolFollowers['id'], $ids);
	}

	public function testListTimelinePagesWithItsOwnLinkAndRejectsCombinedCursors(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$first = $this->createStatus($app, ['status' => 'old'], userId: 'bob')->decodedBody();
		$this->clock->advance(1);
		$second = $this->createStatus($app, ['status' => 'new'], userId: 'bob')->decodedBody();

		$list = $this->listRequest($app, 'POST', '/lists', ['title' => 'Paged'], scopes: ['write:lists'])->decodedBody();
		$this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob'],
		], scopes: ['write:lists']);

		$page = $this->listRequest($app, 'GET', '/timelines/list/' . $list['id'], query: ['limit' => '1']);
		self::assertSame(200, $page->status);
		self::assertSame($second['id'], $page->decodedBody()[0]['id']);
		self::assertStringContainsString('max_id=' . $second['id'], $page->headers['Link']);

		$next = $this->listRequest($app, 'GET', '/timelines/list/' . $list['id'], query: [
			'limit' => '1',
			'max_id' => $second['id'],
		]);
		self::assertSame(200, $next->status);
		self::assertSame($first['id'], $next->decodedBody()[0]['id']);

		$combined = $this->listRequest($app, 'GET', '/timelines/list/' . $list['id'], query: [
			'max_id' => $second['id'],
			'since_id' => $first['id'],
		]);
		self::assertSame(422, $combined->status);

		$missing = $this->listRequest($app, 'GET', '/timelines/list/ghost');
		self::assertSame(404, $missing->status);
	}

	public function testListTimelineIncludesBoostsByListMembers(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'dave']);
		$daveStatus = $this->createStatus($app, ['status' => 'boosted by bob'], userId: 'dave')->decodedBody();
		$boosted = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $daveStatus['id'] . '/reblog',
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $boosted->status);

		$list = $this->listRequest($app, 'POST', '/lists', ['title' => 'Boosters'], scopes: ['write:lists'])->decodedBody();
		$this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob'],
		], scopes: ['write:lists']);

		$timeline = $this->listRequest($app, 'GET', '/timelines/list/' . $list['id']);
		self::assertSame(200, $timeline->status);
		self::assertCount(1, $timeline->decodedBody());
		self::assertSame($boosted->decodedBody()['id'], $timeline->decodedBody()[0]['id']);
		self::assertSame($daveStatus['id'], $timeline->decodedBody()[0]['reblog']['id']);
		self::assertSame('bob', $timeline->decodedBody()[0]['account']['id']);
	}

	public function testExclusiveListsHideTheirMembersFromTheHomeTimeline(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$bobStatus = $this->createStatus($app, ['status' => 'from bob'], userId: 'bob')->decodedBody();
		$this->followAccount($app, 'bob');
		self::assertContains($bobStatus['id'], array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id'));

		$list = $this->listRequest($app, 'POST', '/lists', [
			'title' => 'Quiet',
			'exclusive' => 'true',
		], scopes: ['write:lists'])->decodedBody();
		$this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob'],
		], scopes: ['write:lists']);

		self::assertNotContains($bobStatus['id'], array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id'));

		$this->listRequest($app, 'PUT', '/lists/' . $list['id'], [
			'exclusive' => 'false',
		], scopes: ['write:lists']);
		self::assertContains($bobStatus['id'], array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id'));
	}

	public function testListRoutesEnforceAuthScopesValidationAndDisabledFeature(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);

		self::assertSame(401, $this->listRequest($app, 'GET', '/lists', userId: null)->status);
		self::assertSame(403, $this->listRequest($app, 'GET', '/lists', scopes: ['write:lists'])->status);
		self::assertSame(403, $this->listRequest($app, 'POST', '/lists', [
			'title' => 'Nope',
		], scopes: ['read:lists'])->status);

		$missingTitle = $this->listRequest($app, 'POST', '/lists', [], scopes: ['write:lists']);
		self::assertSame(422, $missingTitle->status);
		self::assertArrayHasKey('title', $missingTitle->decodedBody()['error']['fields']);

		$badPolicy = $this->listRequest($app, 'POST', '/lists', [
			'title' => 'Bad',
			'replies_policy' => 'everyone',
		], scopes: ['write:lists']);
		self::assertSame(422, $badPolicy->status);
		self::assertArrayHasKey('replies_policy', $badPolicy->decodedBody()['error']['fields']);

		$list = $this->listRequest($app, 'POST', '/lists', ['title' => 'Valid'], scopes: ['write:lists'])->decodedBody();
		self::assertSame(404, $this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['ghost'],
		], scopes: ['write:lists'])->status);
		self::assertSame(422, $this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [], scopes: ['write:lists'])->status);
		self::assertSame(404, $this->listRequest($app, 'POST', '/lists/' . $list['id'] . '/accounts', [
			'account_ids' => ['bob'],
		], scopes: ['write:lists'], userId: 'bob')->status);

		$disabled = $this->app(enabled: false, actors: ['alice']);
		self::assertSame(404, $this->listRequest($disabled, 'GET', '/lists')->status);
		self::assertSame(404, $this->listRequest($disabled, 'POST', '/lists', ['title' => 'Hidden'], scopes: ['write:lists'])->status);
	}

	public function testLocalFollowUnfollowAndRelationshipsAreIdempotent(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);

		$followed = $this->followAccount($app, 'bob');
		self::assertSame(200, $followed->status);
		self::assertSame('bob', $followed->decodedBody()['id']);
		self::assertTrue($followed->decodedBody()['following']);
		self::assertFalse($followed->decodedBody()['followed_by']);
		self::assertTrue($followed->decodedBody()['showing_reblogs']);
		self::assertFalse($followed->decodedBody()['blocking']);
		self::assertFalse($followed->decodedBody()['requested']);
		self::assertSame(1, $app->followers->count('bob'));

		$repeated = $this->followAccount($app, 'bob');
		self::assertSame(200, $repeated->status);
		self::assertTrue($repeated->decodedBody()['following']);
		self::assertSame(1, $app->followers->count('bob'));

		$bobView = $this->relationships($app, ['alice'], userId: 'bob');
		self::assertSame(200, $bobView->status);
		self::assertCount(1, $bobView->decodedBody());
		self::assertFalse($bobView->decodedBody()[0]['following']);
		self::assertTrue($bobView->decodedBody()[0]['followed_by']);

		$alice = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/verify_credentials',
			userId: 'alice',
			scopes: ['read:accounts'],
		))->decodedBody();
		self::assertSame(0, $alice['followers_count']);
		self::assertSame(1, $alice['following_count']);

		$bob = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/verify_credentials',
			userId: 'bob',
			scopes: ['read:accounts'],
		))->decodedBody();
		self::assertSame(1, $bob['followers_count']);
		self::assertSame(0, $bob['following_count']);

		$unfollowed = $this->followAccount($app, 'bob', 'unfollow');
		self::assertSame(200, $unfollowed->status);
		self::assertFalse($unfollowed->decodedBody()['following']);
		self::assertSame(0, $app->followers->count('bob'));

		$repeatedUnfollow = $this->followAccount($app, 'bob', 'unfollow');
		self::assertSame(200, $repeatedUnfollow->status);
		self::assertFalse($repeatedUnfollow->decodedBody()['following']);
		$bobViewAfter = $this->relationships($app, ['alice'], userId: 'bob')->decodedBody();
		self::assertFalse($bobViewAfter[0]['followed_by']);
	}

	public function testRemoteFollowUnfollowAndRelationshipsUseFederationLifecycle(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$fetcher = (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
			actorId: $actorId,
			keyId: $actorId . '#main-key',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			publicKeyPem: 'fixture public key',
		));
		$app = $this->app(
			actors: ['alice'],
			remoteActors: $fetcher,
			httpClient: new FakeHttpClient(),
			signingKey: RsaKeyPair::generate(),
		);

		$followed = $this->followAccount($app, $actorId);
		self::assertSame(200, $followed->status);
		self::assertSame($actorId, $followed->decodedBody()['id']);
		self::assertFalse($followed->decodedBody()['following']);
		self::assertTrue($followed->decodedBody()['requested']);
		self::assertSame(1, $app->queue->pendingCount());

		$repeated = $this->followAccount($app, $actorId);
		self::assertSame(200, $repeated->status);
		self::assertSame(1, $app->queue->pendingCount());

		$relationships = $this->relationships($app, [$actorId]);
		self::assertSame(200, $relationships->status);
		self::assertSame($actorId, $relationships->decodedBody()[0]['id']);
		self::assertTrue($relationships->decodedBody()[0]['requested']);

		$unfollowed = $this->followAccount($app, $actorId, 'unfollow');
		self::assertSame(200, $unfollowed->status);
		self::assertFalse($unfollowed->decodedBody()['following']);
		self::assertFalse($unfollowed->decodedBody()['requested']);
		self::assertSame(2, $app->queue->pendingCount());
	}

	public function testHostRemoteReactionsWorkWhenMastodonApiIsDisabled(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$objectId = 'https://remote.example/notes/host-like';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/host-like',
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'Remote status',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		$app = $this->app(
			enabled: false,
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);
		$reactions = $app->reactions;
		self::assertNotNull($reactions);
		$post = $reactions->remotePostFor('alice', $objectId);
		self::assertFalse($reactions->remoteInteractionsFor('alice', $post)['viewer']['favourited']);
		self::assertTrue($reactions->likeRemote('alice', $objectId)['viewer']['favourited']);
		self::assertSame(1, $app->queue->pendingCount());
		self::assertTrue($reactions->likeRemote('alice', $objectId)['viewer']['favourited']);
		self::assertSame(1, $app->queue->pendingCount(), 'A retry does not enqueue a duplicate Like.');
		self::assertFalse($reactions->unlikeRemote('alice', $objectId)['viewer']['favourited']);
		self::assertSame(2, $app->queue->pendingCount());
	}

	public function testRemoteRelationshipReportsInboundBlocks(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$fetcher = (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
			actorId: $actorId,
			keyId: $actorId . '#main-key',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			publicKeyPem: 'fixture public key',
		));
		$inboundBlocks = new InMemoryInboundBlockRepository();
		$inboundBlocks->block('alice', $actorId, 'https://remote.example/activities/block-1');
		$app = $this->app(actors: ['alice'], remoteActors: $fetcher, inboundBlocks: $inboundBlocks);

		$relationship = $this->relationships($app, [$actorId])->decodedBody()[0];
		self::assertTrue($relationship['blocked_by']);
		self::assertFalse($relationship['blocking']);
	}

	public function testAccountProfileAndLocalFollowListsArePublicAndPaginated(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);

		$this->followAccount($app, 'bob', userId: 'alice');
		$this->followAccount($app, 'bob', userId: 'carol');
		$this->followAccount($app, 'carol', userId: 'alice');

		$profile = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/bob',
		));
		self::assertSame(200, $profile->status);
		self::assertSame('bob', $profile->decodedBody()['id']);
		self::assertSame('bob', $profile->decodedBody()['acct']);
		self::assertSame(2, $profile->decodedBody()['followers_count']);
		self::assertSame(0, $profile->decodedBody()['following_count']);

		$followers = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/bob/followers',
			query: ['limit' => '1'],
		));
		self::assertSame(200, $followers->status);
		self::assertCount(1, $followers->decodedBody());
		$firstFollower = $followers->decodedBody()[0]['id'];
		self::assertContains($firstFollower, ['alice', 'carol']);
		self::assertStringContainsString('rel="next"', $followers->headers['Link']);

		$nextFollowers = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/bob/followers',
			query: ['limit' => '1', 'max_id' => $firstFollower],
		));
		self::assertSame(200, $nextFollowers->status);
		self::assertCount(1, $nextFollowers->decodedBody());
		self::assertNotSame($firstFollower, $nextFollowers->decodedBody()[0]['id']);

		$following = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/following',
			query: ['limit' => '1'],
		));
		self::assertSame(200, $following->status);
		self::assertCount(1, $following->decodedBody());
		$firstFollowing = $following->decodedBody()[0]['id'];
		self::assertContains($firstFollowing, ['bob', 'carol']);

		$nextFollowing = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/following',
			query: ['limit' => '1', 'max_id' => $firstFollowing],
		));
		self::assertSame(200, $nextFollowing->status);
		self::assertCount(1, $nextFollowing->decodedBody());
		self::assertNotSame($firstFollowing, $nextFollowing->decodedBody()[0]['id']);

		$missingCursor = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/following',
			query: ['max_id' => 'missing-account'],
		));
		self::assertSame(404, $missingCursor->status);
		self::assertSame('not_found', $missingCursor->decodedBody()['error']['code']);

		$combined = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/following',
			query: ['max_id' => $firstFollowing, 'since_id' => $firstFollowing],
		));
		self::assertSame(422, $combined->status);
	}

	public function testAccountFollowingProjectsRemoteTargetsAsMinimalAccounts(): void
	{
		$following = new InMemoryFollowingRepository();
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
		);
		$following->insert(new FollowedActor(
			id: 'remote-follow',
			localUserId: 'alice',
			actorId: 'https://remote.example/users/bob',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: Time::parse('2026-11-11T10:00:00Z'),
		));

		$response = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/alice/following',
		));

		self::assertSame(200, $response->status);
		self::assertCount(1, $response->decodedBody());
		self::assertSame('https://remote.example/users/bob', $response->decodedBody()[0]['id']);
		self::assertSame('bob', $response->decodedBody()[0]['username']);
		self::assertSame('bob@remote.example', $response->decodedBody()[0]['acct']);
		self::assertSame('https://remote.example/users/bob', $response->decodedBody()[0]['url']);
	}

	public function testAccountProfileHidesUnknownAndRemoteAccountsAndHonoursTheDisabledFeature(): void
	{
		$app = $this->app(actors: ['alice']);

		$missing = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/ghost',
		));
		self::assertSame(404, $missing->status);
		self::assertSame('not_found', $missing->decodedBody()['error']['code']);

		$remote = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/' . rawurlencode('https://remote.example/users/bob'),
		));
		self::assertSame(404, $remote->status);

		$missingFollowers = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/accounts/ghost/followers',
		));
		self::assertSame(404, $missingFollowers->status);

		$disabled = $this->app(enabled: false);
		foreach (['/accounts/alice', '/accounts/alice/followers', '/accounts/alice/following'] as $path) {
			$response = $disabled->handle(new Request(
				'GET',
				MastodonApiConfig::DEFAULT_PREFIX . $path,
			));
			self::assertSame(404, $response->status);
			self::assertSame('mastodon_api_disabled', $response->decodedBody()['error']['code']);
		}
	}

	public function testLocalFollowAddsTheAuthorsPostsToTheHomeTimeline(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, ['status' => 'from bob'], userId: 'bob')->decodedBody();

		$this->followAccount($app, 'bob');

		$home = $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		));
		self::assertSame(200, $home->status);
		self::assertSame([$status['id']], array_column($home->decodedBody()['posts'], 'id'));

		$this->followAccount($app, 'bob', 'unfollow');
		self::assertSame([], $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts']);
	}

	public function testBlockingALocalFollowedAccountHidesItsPostsUntilUnblock(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, ['status' => 'hide me'], userId: 'bob')->decodedBody();
		$bobActor = 'https://social.example/@bob';

		$this->followAccount($app, 'bob');
		self::assertSame([$status['id']], array_column($app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		))->decodedBody()['posts'], 'id'));

		$blocked = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/blocks',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['actor' => $bobActor], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $blocked->status);
		self::assertSame($bobActor, $blocked->decodedBody()['block']['actor']);

		$hidden = $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		));
		self::assertSame(200, $hidden->status);
		self::assertSame([], $hidden->decodedBody()['posts']);

		$blockId = $blocked->decodedBody()['block']['id'];
		self::assertSame(204, $app->handle(new Request(
			'DELETE',
			'/api/v1/blocks/' . $blockId,
			userId: 'alice',
		))->status);

		$restored = $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		));
		self::assertSame([$status['id']], array_column($restored->decodedBody()['posts'], 'id'));
	}

	public function testBlockingTheOriginalAuthorHidesTheirPostWhenBoostedByALocalFollowedAccount(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$status = $this->createStatus($app, ['status' => 'blocked original'], userId: 'bob')->decodedBody();
		$boost = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts/' . rawurlencode($status['id']) . '/boost',
			userId: 'carol',
		));
		self::assertSame(201, $boost->status, $boost->body);
		$this->followAccount($app, 'carol', userId: 'alice');

		$visible = $app->handle(new Request('GET', '/api/v1/timelines/home', userId: 'alice'));
		self::assertSame($boost->decodedBody()['boost']['id'], $visible->decodedBody()['posts'][0]['id']);

		$blocked = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/blocks',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['actor' => 'https://social.example/@bob'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $blocked->status, $blocked->body);

		$home = $app->handle(new Request('GET', '/api/v1/timelines/home', userId: 'alice'));
		self::assertSame(200, $home->status, $home->body);
		self::assertSame([], $home->decodedBody()['posts']);
	}

	public function testHomeTimelineLoadsBoostsInOneBatch(): void
	{
		$boosts = new CountingBoostRepository();
		$app = $this->app(boosts: $boosts, actors: ['alice', 'bob', 'dave']);

		for ($index = 0; $index < 3; ++$index) {
			$this->clock->advance(1);
			$status = $this->createStatus($app, ['status' => 'boost target ' . $index], userId: 'dave')->decodedBody();
			$boost = $app->handle(new Request(
				method: 'POST',
				path: '/api/v1/posts/' . rawurlencode((string) $status['id']) . '/boost',
				userId: 'bob',
			));
			self::assertSame(201, $boost->status, $boost->body);
		}
		$this->followAccount($app, 'bob', userId: 'alice');

		$boosts->resetCounts();
		$home = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			query: ['limit' => '3'],
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $home->status, $home->body);
		$body = $home->decodedBody();
		self::assertCount(3, $body['posts'] ?? $body);
		self::assertSame(0, $boosts->findCalls, 'home classification must not probe boosts per entry');
		self::assertSame(1, $boosts->batchCalls, 'home classification must load the page boosts in one batch');
	}

	public function testHomeTimelineCountsFavouritesInOneBatch(): void
	{
		$favourites = new CountingFavouriteRepository();
		$app = $this->app(favourites: $favourites, actors: ['alice', 'bob']);

		for ($index = 0; $index < 3; ++$index) {
			$this->clock->advance(1);
			$this->createStatus($app, ['status' => 'counted ' . $index], userId: 'bob');
		}
		$this->followAccount($app, 'bob', userId: 'alice');

		$favourites->resetCounts();
		$home = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			query: ['limit' => '3'],
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $home->status, $home->body);
		$body = $home->decodedBody();
		self::assertCount(3, $body['posts'] ?? $body);
		self::assertSame(0, $favourites->countForPostCalls, 'home presentation must not count favourites per entry');
		self::assertSame(1, $favourites->countsForPostsCalls, 'home presentation must count favourites in one batch');
	}

	public function testPublicTimelineFavouritesCountIncludesInboundRemoteLikes(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, ['status' => 'liked remotely'], userId: 'alice')->decodedBody();
		self::assertNotNull($app->reactions);

		$actor = new RemoteActor(
			actorId: 'https://remote.example/users/carol',
			keyId: 'https://remote.example/users/carol#main-key',
			inboxUrl: 'https://remote.example/users/carol/inbox',
			publicKeyPem: 'test-public-key',
		);
		$app->reactions->receiveLike($actor, [
			'id' => 'https://remote.example/activities/like-batch-1',
			'type' => 'Like',
			'actor' => $actor->actorId,
			'object' => $status['uri'],
		]);

		// Anonymous reads: a signed-in reader without an explicit opt-in
		// gets zeroed counts by design (hide_counts defaults to true).
		$detail = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode((string) $status['id']),
		));
		self::assertSame(200, $detail->status, $detail->body);
		self::assertSame(1, $detail->decodedBody()['favourites_count'], 'the detail projection counts inbound remote likes');

		$public = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		));
		self::assertSame(200, $public->status, $public->body);
		$row = null;
		foreach ($public->decodedBody() as $candidate) {
			if (($candidate['id'] ?? null) === $status['id']) {
				$row = $candidate;
			}
		}
		self::assertNotNull($row);
		self::assertSame(1, $row['favourites_count'], 'the list projection must count inbound remote likes exactly like the detail projection');
	}

	public function testHomeTimelineFillsPastRecentBoostsOfBlockedLocalAuthors(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol', 'dave']);
		$visibleStatus = $this->createStatus($app, ['status' => 'older visible boost'], userId: 'dave')->decodedBody();
		$visibleBoost = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts/' . rawurlencode($visibleStatus['id']) . '/boost',
			userId: 'carol',
		));
		self::assertSame(201, $visibleBoost->status, $visibleBoost->body);

		for ($index = 0; $index < 3; ++$index) {
			$this->clock->advance(1);
			$blockedStatus = $this->createStatus(
				$app,
				['status' => 'blocked boost ' . $index],
				userId: 'bob',
			)->decodedBody();
			$boost = $app->handle(new Request(
				method: 'POST',
				path: '/api/v1/posts/' . rawurlencode($blockedStatus['id']) . '/boost',
				userId: 'carol',
			));
			self::assertSame(201, $boost->status, $boost->body);
		}

		$this->followAccount($app, 'carol', userId: 'alice');
		$blocked = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/blocks',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['actor' => 'https://social.example/@bob'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $blocked->status, $blocked->body);

		$home = $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			query: ['limit' => '1'],
			userId: 'alice',
		));
		self::assertSame(200, $home->status, $home->body);
		self::assertSame($visibleStatus['id'], $home->decodedBody()['posts'][0]['object_id'] ?? null);
		self::assertSame('boost', $home->decodedBody()['posts'][0]['kind'] ?? null);
	}

	public function testAccountStatusesRespectLocalFollowerVisibility(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$status = $this->createStatus($app, [
			'status' => 'followers only',
			'visibility' => 'private',
		], userId: 'bob')->decodedBody();
		$path = MastodonApiConfig::DEFAULT_PREFIX . '/accounts/bob/statuses';
		$detailPath = MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'];

		self::assertSame([], $app->handle(new Request('GET', $path))->decodedBody());
		self::assertSame([], $app->handle(new Request('GET', $path, userId: 'alice'))->decodedBody());
		self::assertSame(404, $app->handle(new Request('GET', $detailPath, userId: 'alice'))->status);

		$this->followAccount($app, 'bob');
		self::assertSame(200, $app->handle(new Request('GET', $detailPath, userId: 'alice'))->status);
		self::assertSame(200, $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/favourite',
			userId: 'alice',
			scopes: ['write:favourites'],
		))->status);

		$aliceStatuses = $app->handle(new Request('GET', $path, userId: 'alice'))->decodedBody();
		self::assertSame([$status['id']], array_column($aliceStatuses, 'id'));
		self::assertTrue($aliceStatuses[0]['favourited']);
		self::assertSame([$status['id']], array_column(
			$app->handle(new Request('GET', $path, userId: 'bob'))->decodedBody(),
			'id',
		));
		self::assertSame([], $app->handle(new Request('GET', $path, userId: 'carol'))->decodedBody());
		self::assertSame([], $app->handle(new Request('GET', $path))->decodedBody());

		$this->followAccount($app, 'bob', 'unfollow');
		self::assertSame([], $app->handle(new Request('GET', $path, userId: 'alice'))->decodedBody());
		self::assertSame(404, $app->handle(new Request('GET', $detailPath, userId: 'alice'))->status);
	}

	public function testLocalFollowRejectsSelfUnknownAndMissingAuthOrScope(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);

		$self = $this->followAccount($app, 'alice');
		self::assertSame(422, $self->status);
		self::assertSame('validation_failed', $self->decodedBody()['error']['code']);
		self::assertArrayHasKey('id', $self->decodedBody()['error']['fields']);
		self::assertSame(0, $app->followers->count('alice'));

		self::assertSame(404, $this->followAccount($app, 'nobody')->status);
		self::assertSame(401, $this->followAccount($app, 'bob', userId: null)->status);
		self::assertSame(403, $this->followAccount($app, 'bob', scopes: ['write:statuses'])->status);
		self::assertSame(0, $app->followers->count('bob'));

		$parent = $this->followAccount($app, 'bob', scopes: ['write']);
		self::assertSame(200, $parent->status);
		self::assertTrue($parent->decodedBody()['following']);

		$disabled = $this->app(enabled: false, actors: ['alice', 'bob']);
		$hidden = $this->followAccount($disabled, 'bob');
		self::assertSame(404, $hidden->status);
		self::assertSame('mastodon_api_disabled', $hidden->decodedBody()['error']['code']);

		$unconfigured = $this->app(actors: null);
		$missing = $this->followAccount($unconfigured, 'bob');
		self::assertSame(503, $missing->status);
		self::assertSame('follows_not_configured', $missing->decodedBody()['error']['code']);

		$noInstanceUrl = $this->app(instanceUrl: null, actors: ['alice', 'bob']);
		$badConfig = $this->followAccount($noInstanceUrl, 'bob');
		self::assertSame(503, $badConfig->status);
		self::assertSame('instance_not_configured', $badConfig->decodedBody()['error']['code']);
	}

	public function testRelationshipsAcceptScalarAndArrayIdsAndValidateThem(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$this->followAccount($app, 'bob');

		$scalar = $this->relationships($app, 'bob');
		self::assertSame(200, $scalar->status);
		self::assertCount(1, $scalar->decodedBody());
		self::assertTrue($scalar->decodedBody()[0]['following']);

		$duplicates = $this->relationships($app, ['bob', 'bob', 'carol']);
		self::assertSame(200, $duplicates->status);
		self::assertSame(['bob', 'carol'], array_column($duplicates->decodedBody(), 'id'));

		$missing = $this->relationships($app, []);
		self::assertSame(422, $missing->status);
		self::assertSame('validation_failed', $missing->decodedBody()['error']['code']);

		$unknown = $this->relationships($app, ['nobody']);
		self::assertSame(404, $unknown->status);

		$anonymous = $this->relationships($app, ['bob'], userId: null);
		self::assertSame(401, $anonymous->status);
		$wrongScope = $this->relationships($app, ['bob'], scopes: ['read:accounts']);
		self::assertSame(403, $wrongScope->status);
		$parentScope = $this->relationships($app, ['bob'], scopes: ['read']);
		self::assertSame(200, $parentScope->status);

		$disabled = $this->relationships($this->app(enabled: false, actors: ['alice', 'bob']), ['bob']);
		self::assertSame(404, $disabled->status);
		self::assertSame('mastodon_api_disabled', $disabled->decodedBody()['error']['code']);

		$tooMany = array_map(static fn (int $index): string => 'id-' . $index, range(1, 101));
		self::assertSame(422, $this->relationships($app, $tooMany)->status);
	}

	public function testMastodonFollowRequestsListAndAuthorizeRejectUseAccountIds(): void
	{
		$app = $this->app();
		$actors = [
			'https://remote.example/users/bob',
			'https://remote.example/users/carol',
			'https://remote.example/users/dave',
		];
		foreach ($actors as $actorId) {
			$app->followers->follow(
				new FollowActor('alice', $actorId, 'https://remote.example/inbox'),
				requiresApproval: true,
				followActivity: [
					'id' => $actorId . '/follows/alice',
					'type' => 'Follow',
					'actor' => $actorId,
					'object' => 'https://social.example/@alice',
				],
			);
		}

		$pendingIds = [];
		$maxId = null;
		for ($page = 0; $page < 4; $page++) {
			$query = ['limit' => '1'];
			if ($maxId !== null) {
				$query['max_id'] = $maxId;
			}
			$response = $app->handle(new Request(
				method: 'GET',
				path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests',
				query: $query,
				userId: 'alice',
				scopes: ['read:follows'],
			));
			self::assertSame(200, $response->status);
			$accounts = $response->decodedBody();
			if ($accounts === []) {
				break;
			}
			self::assertArrayHasKey('username', $accounts[0]);
			$pendingIds[] = $accounts[0]['id'];
			$link = $response->header('Link');
			if ($link === null) {
				break;
			}
			parse_str((string) parse_url(substr($link, 1, strpos($link, '>') - 1), PHP_URL_QUERY), $linkQuery);
			$maxId = $linkQuery['max_id'] ?? null;
		}

		self::assertCount(3, array_unique($pendingIds), 'same-second requests must paginate without gaps or duplicates');
		self::assertEqualsCanonicalizing($actors, $pendingIds);
		$newer = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests',
			query: ['limit' => '10', 'since_id' => $pendingIds[2]],
			userId: 'alice',
			scopes: ['read:follows'],
		));
		self::assertEqualsCanonicalizing(array_slice($pendingIds, 0, 2), array_column($newer->decodedBody(), 'id'));

		$afterMin = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests',
			query: ['limit' => '10', 'min_id' => $pendingIds[2]],
			userId: 'alice',
			scopes: ['read:follows'],
		));
		self::assertSame(200, $afterMin->status);
		self::assertEqualsCanonicalizing(array_slice($pendingIds, 0, 2), array_column($afterMin->decodedBody(), 'id'));

		$authorized = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests/' . rawurlencode($actors[0]) . '/authorize',
			userId: 'alice',
			scopes: ['write:follows'],
		));
		self::assertSame(200, $authorized->status);
		self::assertSame($actors[0], $authorized->decodedBody()['id']);
		self::assertTrue($authorized->decodedBody()['followed_by']);

		$rejected = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests/' . rawurlencode($actors[1]) . '/reject',
			userId: 'alice',
			scopes: ['write:follows'],
		));
		self::assertSame(200, $rejected->status);
		self::assertFalse($rejected->decodedBody()['followed_by']);

		self::assertSame(404, $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests/' . rawurlencode($actors[0]) . '/authorize',
			userId: 'alice',
			scopes: ['write:follows'],
		))->status);
		self::assertSame(403, $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests/' . rawurlencode($actors[2]) . '/authorize',
			userId: 'alice',
			scopes: ['read:follows'],
		))->status);
		self::assertSame(401, $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests',
		))->status);
		self::assertSame(403, $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests',
			userId: 'alice',
			scopes: ['read:accounts'],
		))->status);
		self::assertSame(404, $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/follow_requests/' . rawurlencode($actors[2]) . '/authorize',
			userId: 'carol',
			scopes: ['write:follows'],
		))->status);
	}

	public function testAnExistingAttachmentIsProjectedOnTheStatus(): void
	{
		$app = $this->app();
		self::assertNotNull($app->media);
		$attachment = $app->media->upload('alice', $this->png(), 'a test image');

		$created = $this->createStatus($app, [
			'status' => 'with media',
			'media_ids' => [$attachment->id],
		]);
		self::assertSame(200, $created->status);
		$media = $created->decodedBody()['media_attachments'];
		self::assertCount(1, $media);
		self::assertSame($attachment->id, $media[0]['id']);
		self::assertSame('a test image', $media[0]['description']);
		self::assertStringContainsString('/api/v1/media/' . $attachment->id, $media[0]['url']);
	}

	public function testThePrefixIsConfigurableAndDoesNotShadowTheCoreApi(): void
	{
		$app = $this->app(prefix: '/compat/mastodon');

		self::assertSame(200, $app->handle(new Request('GET', '/compat/mastodon/instance'))->status);
		self::assertSame(404, $app->handle(new Request('GET', '/api/mastodon/v1/instance'))->status);
		self::assertSame(200, $app->handle(new Request('GET', '/api/v1/instance'))->status);

		$created = $app->handle(new Request(
			method: 'POST',
			path: '/compat/mastodon/statuses',
			headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: 'status=custom-prefix',
			userId: 'alice',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $created->status);
		self::assertSame(200, $app->handle(new Request(
			'GET',
			'/compat/mastodon/statuses/' . $created->decodedBody()['id'],
		))->status);
		self::assertSame(200, $this->favourite(
			$app,
			$created->decodedBody()['id'],
			prefix: '/compat/mastodon',
		)->status);

		$uploaded = $this->upload($app, $this->png(), 'custom prefix', prefix: '/compat/mastodon');
		self::assertSame(200, $uploaded->status);
		self::assertStringContainsString('/api/v1/media/', $uploaded->decodedBody()['url']);
		self::assertSame(200, $this->updateMedia(
			$app,
			$uploaded->decodedBody()['id'],
			['description' => 'custom update'],
			prefix: '/compat/mastodon',
		)->status);
		self::assertSame(200, $this->deleteMedia(
			$app,
			$uploaded->decodedBody()['id'],
			prefix: '/compat/mastodon',
		)->status);
	}

	public function testSearchFindsLocalAccountsAndStatuses(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$this->createStatus($app, ['status' => 'alice says hello']);
		$this->createStatus($app, ['status' => 'bob says hello'], userId: 'bob');

		$all = $this->search($app, [
			'q' => 'alice',
			'resolve' => 'true',
			'exclude_unreviewed' => 'false',
		]);
		self::assertSame(200, $all->status);
		self::assertCount(1, $all->decodedBody()['accounts']);
		self::assertSame('alice', $all->decodedBody()['accounts'][0]['id']);
		self::assertCount(1, $all->decodedBody()['statuses']);
		self::assertSame('alice', $all->decodedBody()['statuses'][0]['account']['id']);
		self::assertSame([], $all->decodedBody()['hashtags']);

		$statuses = $this->search($app, ['q' => 'hello', 'type' => 'statuses']);
		self::assertCount(2, $statuses->decodedBody()['statuses']);
		self::assertSame([], $statuses->decodedBody()['accounts']);

		$accounts = $this->search($app, ['q' => 'hello', 'type' => 'accounts']);
		self::assertSame([], $accounts->decodedBody()['accounts']);
		self::assertSame([], $accounts->decodedBody()['statuses']);

		$hashtags = $this->search($app, ['q' => 'hello', 'type' => 'hashtags']);
		self::assertSame([], $hashtags->decodedBody()['accounts']);
		self::assertSame([], $hashtags->decodedBody()['statuses']);
		self::assertSame([], $hashtags->decodedBody()['hashtags']);
	}

	public function testSearchCanBeLimitedToFollowedAccountsAndToAnOffsetPage(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$this->createStatus($app, ['status' => 'alice hello one']);
		$this->createStatus($app, ['status' => 'alice hello two']);
		$this->createStatus($app, ['status' => 'bob hello three'], userId: 'bob');

		$all = $this->search($app, ['q' => 'hello', 'type' => 'statuses', 'limit' => '2']);
		$next = $this->search($app, ['q' => 'hello', 'type' => 'statuses', 'limit' => '2', 'offset' => '2']);
		self::assertCount(2, $all->decodedBody()['statuses']);
		self::assertCount(1, $next->decodedBody()['statuses']);
		self::assertNotSame($all->decodedBody()['statuses'][0]['id'], $next->decodedBody()['statuses'][0]['id']);

		$this->followAccount($app, 'bob');
		$following = $this->search($app, [
			'q' => 'hello',
			'type' => 'statuses',
			'following' => 'true',
		]);
		self::assertCount(1, $following->decodedBody()['statuses']);
		self::assertSame('bob', $following->decodedBody()['statuses'][0]['account']['id']);

		$followingAccounts = $this->search($app, [
			'q' => 'bob',
			'type' => 'accounts',
			'following' => 'true',
		]);
		self::assertCount(1, $followingAccounts->decodedBody()['accounts']);
		self::assertSame('bob', $followingAccounts->decodedBody()['accounts'][0]['id']);
	}

	public function testSearchHidesPrivateAndDeletedStatuses(): void
	{
		$app = $this->app();
		$private = $this->createStatus($app, [
			'status' => 'private hello',
			'visibility' => 'private',
		])->decodedBody();
		$public = $this->createStatus($app, ['status' => 'public hello'])->decodedBody();

		self::assertCount(1, $this->search($app, ['q' => 'hello'])->decodedBody()['statuses']);

		$app->handle(new Request(
			method: 'DELETE',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $public['id'],
			userId: 'alice',
			scopes: ['write:statuses'],
		));

		self::assertSame([], $this->search($app, ['q' => 'hello'])->decodedBody()['statuses']);
		self::assertSame($private['id'], $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $private['id'],
			userId: 'alice',
		))->decodedBody()['id']);
	}

	public function testSearchRejectsMissingOrUnknownInputAndRequiresItsScope(): void
	{
		$app = $this->app();

		$missing = $this->search($app, ['type' => 'statuses']);
		self::assertSame(422, $missing->status);
		self::assertSame('validation_failed', $missing->decodedBody()['error']['code']);

		$unknown = $this->search($app, ['q' => 'hello', 'type' => 'unknown']);
		self::assertSame(422, $unknown->status);
		self::assertSame('validation_failed', $unknown->decodedBody()['error']['code']);

		$anonymous = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/search?q=hello',
		));
		self::assertSame(401, $anonymous->status);

		$wrongScope = $this->search($app, ['q' => 'hello'], scopes: ['read:accounts']);
		self::assertSame(403, $wrongScope->status);
		self::assertSame('insufficient_scope', $wrongScope->decodedBody()['error']['code']);

		self::assertSame(200, $this->search($app, ['q' => 'alice'], scopes: ['read'])->status);

		$disabled = $this->search($this->app(enabled: false), ['q' => 'alice']);
		self::assertSame(404, $disabled->status);
		self::assertSame('mastodon_api_disabled', $disabled->decodedBody()['error']['code']);
	}

	public function testSearchReportsMissingLocalCapabilities(): void
	{
		$app = $this->app(actors: null);

		$accounts = $this->search($app, ['q' => 'alice', 'type' => 'accounts']);
		self::assertSame(503, $accounts->status);
		self::assertSame('search_not_configured', $accounts->decodedBody()['error']['code']);

		$following = $this->search($app, ['q' => 'alice', 'following' => 'true']);
		self::assertSame(503, $following->status);
		self::assertSame('search_not_configured', $following->decodedBody()['error']['code']);
	}

	public function testSearchResolveFetchesOnlyAnExactRemoteAccountHandle(): void
	{
		$remote = new FakeMastodonRemoteActorSearch(new RemoteActorProfile(
			actorId: 'https://remote.example/users/bob',
			handle: 'bob@remote.example',
			displayName: 'Bob Remote',
			summary: '<hello> & welcome',
			avatarUrl: 'https://remote.example/avatar.png',
			headerUrl: null,
			aliases: ['@bob@remote.example'],
			fetchedAt: $this->clock->now(),
			createdAt: Time::parse('2020-01-02T03:04:05Z'),
			locked: true,
		));
		$app = $this->app(remoteActorSearch: $remote);

		$resolved = $this->search($app, [
			'q' => '@bob@remote.example',
			'type' => 'accounts',
			'resolve' => 'true',
		]);
		self::assertSame(200, $resolved->status, $resolved->body);
		self::assertSame(1, count($remote->lookups));
		self::assertSame('bob@remote.example', $remote->lookups[0]);
		$account = $resolved->decodedBody()['accounts'][0];
		self::assertSame('https://remote.example/users/bob', $account['id']);
		self::assertSame('bob', $account['username']);
		self::assertSame('bob@remote.example', $account['acct']);
		self::assertTrue($account['locked']);
		self::assertFalse($account['bot']);
		self::assertSame('2020-01-02T03:04:05.000Z', $account['created_at']);
		self::assertSame('<p>&lt;hello&gt; &amp; welcome</p>', $account['note']);

		$this->search($app, ['q' => '@alice@remote.example', 'type' => 'accounts']);
		$this->search($app, ['q' => 'https://127.0.0.1/admin', 'resolve' => 'true']);
		$this->search($app, ['q' => '@carol@remote.example', 'type' => 'statuses', 'resolve' => 'true']);
		$this->search($app, ['q' => '@dave@remote.example', 'resolve' => 'true', 'offset' => '1']);
		self::assertCount(1, $remote->lookups, 'Only first-page explicit exact account resolution may use the remote lookup.');
	}

	public function testResolvedRemoteAccountSearchHonorsFollowFilterAndReportsLookupFailure(): void
	{
		$profile = new RemoteActorProfile(
			actorId: 'https://remote.example/users/bob',
			handle: 'bob@remote.example',
			displayName: 'Bob Remote',
			summary: '',
			avatarUrl: null,
			headerUrl: null,
			aliases: [],
			fetchedAt: $this->clock->now(),
		);
		$remote = new FakeMastodonRemoteActorSearch($profile);
		$app = $this->app(remoteActorSearch: $remote);
		$followingOnly = $this->search($app, [
			'q' => 'bob@remote.example',
			'type' => 'accounts',
			'following' => 'true',
			'resolve' => 'true',
		]);
		self::assertSame(200, $followingOnly->status, $followingOnly->body);
		self::assertSame([], $followingOnly->decodedBody()['accounts']);

		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-bob',
			localUserId: 'alice',
			actorId: 'https://remote.example/users/bob',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$followedApp = $this->app(
			followingRepository: $following,
			remoteActorSearch: new FakeMastodonRemoteActorSearch($profile),
		);
		$followed = $this->search($followedApp, [
			'q' => 'bob@remote.example',
			'type' => 'accounts',
			'following' => 'true',
			'resolve' => 'true',
		]);
		self::assertSame('https://remote.example/users/bob', $followed->decodedBody()['accounts'][0]['id']);

		$failed = new FakeMastodonRemoteActorSearch(null, 'webfinger_timeout');
		$error = $this->search($this->app(remoteActorSearch: $failed), [
			'q' => 'bob@remote.example',
			'resolve' => 'true',
		]);
		self::assertSame(503, $error->status);
		self::assertSame('remote_search_failed', $error->decodedBody()['error']['code']);
	}

	public function testSearchResolvesStatusUrlsToTheirObjects(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, ['status' => 'resolve me'])->decodedBody();

		$resolved = $this->search($app, [
			'q' => 'https://social.example/api/v1/posts/' . $status['id'],
			'resolve' => 'true',
		]);
		self::assertSame(200, $resolved->status, $resolved->body);
		self::assertCount(1, $resolved->decodedBody()['statuses']);
		self::assertSame($status['id'], $resolved->decodedBody()['statuses'][0]['id']);

		$compat = $this->search($app, [
			'q' => 'https://social.example' . MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($status['id']),
			'type' => 'statuses',
			'resolve' => 'true',
		]);
		self::assertSame($status['id'], $compat->decodedBody()['statuses'][0]['id']);

		// Without resolve the URL stays an ordinary search query.
		$plain = $this->search($app, [
			'q' => 'https://social.example/api/v1/posts/' . $status['id'],
			'type' => 'statuses',
		]);
		self::assertSame([], $plain->decodedBody()['statuses']);

		// A URL that names no visible object contributes no status.
		$unknown = $this->search($app, [
			'q' => 'https://remote.example/notes/999',
			'resolve' => 'true',
		]);
		self::assertSame([], $unknown->decodedBody()['statuses']);
	}

	public function testSearchScopesStatusResultsToTheGivenAccount(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$this->createStatus($app, ['status' => 'alice hello']);
		$this->createStatus($app, ['status' => 'bob hello'], userId: 'bob');
		$this->createStatus($app, ['status' => 'bob private hello', 'visibility' => 'private'], userId: 'bob');

		$scoped = $this->search($app, [
			'q' => 'hello',
			'type' => 'statuses',
			'account_id' => 'bob',
		]);
		self::assertSame(200, $scoped->status, $scoped->body);
		self::assertCount(1, $scoped->decodedBody()['statuses']);
		self::assertSame('bob', $scoped->decodedBody()['statuses'][0]['account']['id']);

		$unknown = $this->search($app, [
			'q' => 'hello',
			'type' => 'statuses',
			'account_id' => 'carol',
		]);
		self::assertSame([], $unknown->decodedBody()['statuses']);

		// account_id narrows statuses only; the accounts collection is unaffected.
		$accounts = $this->search($app, [
			'q' => 'bob',
			'type' => 'accounts',
			'account_id' => 'alice',
		]);
		self::assertCount(1, $accounts->decodedBody()['accounts']);
		self::assertSame('bob', $accounts->decodedBody()['accounts'][0]['id']);

		// following=true intersects with account_id.
		$this->followAccount($app, 'bob');
		$followed = $this->search($app, [
			'q' => 'hello',
			'type' => 'statuses',
			'following' => 'true',
			'account_id' => 'bob',
		]);
		self::assertCount(1, $followed->decodedBody()['statuses']);
		$notFollowed = $this->search($app, [
			'q' => 'hello',
			'type' => 'statuses',
			'following' => 'true',
			'account_id' => 'alice',
		]);
		self::assertSame([], $notFollowed->decodedBody()['statuses']);
	}

	public function testSearchHidesStatusesByBlockedOrMutedAccounts(): void
	{
		$blocks = new InMemoryBlockRepository();
		$blocks->insert(new Block('alice-bob', 'alice', 'https://social.example/@bob', $this->clock->now()));
		$app = $this->app(actors: ['alice', 'bob', 'carol'], blockRepository: $blocks);
		$this->createStatus($app, ['status' => 'alice hello']);
		$this->createStatus($app, ['status' => 'bob hello'], userId: 'bob');
		$this->createStatus($app, ['status' => 'carol hello'], userId: 'carol');

		$results = $this->search($app, ['q' => 'hello', 'type' => 'statuses']);
		self::assertCount(2, $results->decodedBody()['statuses']);
		$authors = array_map(
			static fn (array $status): string => $status['account']['id'],
			$results->decodedBody()['statuses'],
		);
		sort($authors);
		self::assertSame(['alice', 'carol'], $authors);

		// A block also scopes account_id search: the blocked author's posts
		// stay hidden even when the scope names them directly.
		$scoped = $this->search($app, [
			'q' => 'hello',
			'type' => 'statuses',
			'account_id' => 'bob',
		]);
		self::assertSame([], $scoped->decodedBody()['statuses']);

		// The blocked account leaves the accounts collection as well.
		$accounts = $this->search($app, ['q' => 'bob', 'type' => 'accounts']);
		self::assertSame([], $accounts->decodedBody()['accounts']);

		// A mute hides the author's statuses but not account discovery.
		$this->muteAccount($app, 'carol');
		$muted = $this->search($app, ['q' => 'hello', 'type' => 'statuses']);
		self::assertSame(
			['alice'],
			array_map(
				static fn (array $status): string => $status['account']['id'],
				$muted->decodedBody()['statuses'],
			),
		);
		$mutedAccounts = $this->search($app, ['q' => 'carol', 'type' => 'accounts']);
		self::assertCount(1, $mutedAccounts->decodedBody()['accounts']);
	}

	public function testSearchResolveImportsAnUnknownPublicRemoteStatus(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$importer = new FakeMastodonRemotePostImporter($remotePosts);
		$app = $this->app(remotePostRepository: $remotePosts, remotePostImporter: $importer);

		$resolved = $this->search($app, [
			'q' => 'https://remote.example/users/carol/statuses/1',
			'type' => 'statuses',
			'resolve' => 'true',
		]);
		self::assertSame(200, $resolved->status, $resolved->body);
		self::assertSame(1, $importer->calls);
		self::assertCount(1, $resolved->decodedBody()['statuses']);
		self::assertSame(
			'https://remote.example/users/carol/statuses/1',
			$resolved->decodedBody()['statuses'][0]['id'],
		);
		self::assertSame(
			'https://remote.example/users/carol',
			$resolved->decodedBody()['statuses'][0]['account']['id'],
		);

		// The second resolve is a cache hit: the stored row answers without
		// another importer call.
		$again = $this->search($app, [
			'q' => 'https://remote.example/users/carol/statuses/1',
			'type' => 'statuses',
			'resolve' => 'true',
		]);
		self::assertCount(1, $again->decodedBody()['statuses']);
		self::assertSame(1, $importer->calls);
	}

	public function testSearchResolveNeverLeaksBlockedOrFollowersOnlyRemoteStatuses(): void
	{
		$blockedPosts = new InMemoryRemotePostRepository();
		$blocks = new InMemoryBlockRepository();
		$blocks->insert(new Block(
			'alice-carol',
			'alice',
			'https://remote.example/users/carol',
			$this->clock->now(),
		));
		$blockedApp = $this->app(
			remotePostRepository: $blockedPosts,
			remotePostImporter: new FakeMastodonRemotePostImporter($blockedPosts),
			blockRepository: $blocks,
		);
		$blocked = $this->search($blockedApp, [
			'q' => 'https://remote.example/users/carol/statuses/1',
			'type' => 'statuses',
			'resolve' => 'true',
		]);
		self::assertSame([], $blocked->decodedBody()['statuses']);

		$followersPosts = new InMemoryRemotePostRepository();
		$followersApp = $this->app(
			remotePostRepository: $followersPosts,
			remotePostImporter: new FakeMastodonRemotePostImporter(
				$followersPosts,
				audience: Visibility::Followers,
			),
		);
		$hidden = $this->search($followersApp, [
			'q' => 'https://remote.example/users/carol/statuses/2',
			'type' => 'statuses',
			'resolve' => 'true',
		]);
		self::assertSame([], $hidden->decodedBody()['statuses']);

		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-alice-carol',
			localUserId: 'alice',
			actorId: 'https://remote.example/users/carol',
			inboxUrl: 'https://remote.example/users/carol/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$followedApp = $this->app(
			followingRepository: $following,
			remotePostRepository: $followersPosts,
			remotePostImporter: new FakeMastodonRemotePostImporter(
				$followersPosts,
				audience: Visibility::Followers,
			),
		);
		$visible = $this->search($followedApp, [
			'q' => 'https://remote.example/users/carol/statuses/2',
			'type' => 'statuses',
			'resolve' => 'true',
		]);
		self::assertCount(1, $visible->decodedBody()['statuses']);
	}

	public function testAccountLookupResolvesLocalAndExactRemoteHandles(): void
	{
		$remote = new FakeMastodonRemoteActorSearch(new RemoteActorProfile(
			actorId: 'https://remote.example/users/bob',
			handle: 'bob@remote.example',
			displayName: 'Bob Remote',
			summary: 'Remote profile',
			avatarUrl: null,
			headerUrl: null,
			aliases: [],
			fetchedAt: $this->clock->now(),
		));
		$app = $this->app(remoteActorSearch: $remote);
		$local = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/accounts/lookup', query: ['acct' => 'alice'], userId: 'alice', scopes: ['read:accounts']));
		self::assertSame(200, $local->status, $local->body);
		self::assertSame('alice', $local->decodedBody()['username']);
		self::assertCount(0, $remote->lookups);

		$remoteResponse = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/accounts/lookup', query: ['acct' => '@bob@remote.example'], userId: 'alice', scopes: ['read:accounts']));
		self::assertSame(200, $remoteResponse->status, $remoteResponse->body);
		self::assertSame('https://remote.example/users/bob', $remoteResponse->decodedBody()['id']);
		self::assertSame(['bob@remote.example'], $remote->lookups);
	}

	public function testAccountLookupRequiresScopeAndDoesNotLeakBlockedRemoteAccounts(): void
	{
		$profile = new RemoteActorProfile(
			actorId: 'https://remote.example/users/bob', handle: 'bob@remote.example', displayName: 'Bob',
			summary: '', avatarUrl: null, headerUrl: null, aliases: [], fetchedAt: $this->clock->now(),
		);
		$blocks = new InMemoryBlockRepository();
		$blocks->insert(new Block('alice-bob', 'alice', $profile->actorId, $this->clock->now()));
		$app = $this->app(remoteActorSearch: new FakeMastodonRemoteActorSearch($profile), blockRepository: $blocks);

		$wrongScope = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/accounts/lookup', query: ['acct' => 'bob@remote.example'], userId: 'alice', scopes: ['read:statuses']));
		self::assertSame(403, $wrongScope->status);
		$blocked = $app->handle(new Request('GET', MastodonApiConfig::DEFAULT_PREFIX . '/accounts/lookup', query: ['acct' => 'bob@remote.example'], userId: 'alice', scopes: ['read:accounts']));
		self::assertSame(404, $blocked->status);
	}

	public function testAccountLookupValidatesInputAndReportsRemoteResolverFailure(): void
	{
		$app = $this->app(remoteActorSearch: new FakeMastodonRemoteActorSearch(null, 'webfinger_timeout'));
		$path = MastodonApiConfig::DEFAULT_PREFIX . '/accounts/lookup';
		$anonymous = $app->handle(new Request('GET', $path, query: ['acct' => 'bob@remote.example']));
		self::assertSame(401, $anonymous->status);

		$missing = $app->handle(new Request('GET', $path, userId: 'alice', scopes: ['read:accounts']));
		self::assertSame(422, $missing->status);

		$failed = $app->handle(new Request('GET', $path, query: ['acct' => 'bob@remote.example'], userId: 'alice', scopes: ['read:accounts']));
		self::assertSame(503, $failed->status);
		self::assertSame('remote_search_failed', $failed->decodedBody()['error']['code']);

		$invalid = $app->handle(new Request('GET', $path, query: ['acct' => 'https://127.0.0.1/admin'], userId: 'alice', scopes: ['read:accounts']));
		self::assertSame(404, $invalid->status);
	}

	public function testDirectVisibilityWithoutARecipientAndMissingInputAreRejected(): void
	{
		$app = $this->app();

		$direct = $this->createStatus($app, ['status' => 'private', 'visibility' => 'direct']);
		self::assertSame(422, $direct->status);
		self::assertSame('validation_failed', $direct->decodedBody()['error']['code']);

		$missing = $this->createStatus($app, []);
		self::assertSame(422, $missing->status);
		self::assertSame('validation_failed', $missing->decodedBody()['error']['code']);
	}

	public function testDirectStatusesUseLocalMentionsAndRepliesExposeTheirTarget(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);

		$direct = $this->createStatus($app, [
			'status' => '@bob the secret',
			'visibility' => 'direct',
		]);
		self::assertSame(200, $direct->status);
		$body = $direct->decodedBody();
		self::assertSame('direct', $body['visibility']);
		self::assertSame(['bob'], array_column($body['mentions'], 'id'));

		self::assertSame(200, $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $body['id'],
			userId: 'bob',
		))->status);
		self::assertSame(404, $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $body['id'],
			userId: 'carol',
		))->status);

		$explicit = $this->createStatus($app, [
			'status' => 'explicit audience',
			'visibility' => 'direct',
			'recipient_ids' => ['bob'],
		])->decodedBody();
		self::assertSame(['bob'], array_column($explicit['mentions'], 'id'));

		// A full remote handle must not be reduced to the known local id
		// `carol`; direct delivery in this slice only addresses local ids.
		self::assertSame(422, $this->createStatus($app, [
			'status' => '@bob@carol',
			'visibility' => 'direct',
		])->status);

		$parent = $this->createStatus($app, ['status' => 'parent'], userId: 'bob')->decodedBody();
		$reply = $this->createStatus($app, [
			'status' => 'a reply',
			'in_reply_to_id' => $parent['id'],
		])->decodedBody();
		self::assertSame($parent['id'], $reply['in_reply_to_id']);
		self::assertSame('bob', $reply['in_reply_to_account_id']);
	}

	public function testAReplyToARemoteStatusKeepsTheCanonicalParent(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$remoteObjectId = 'https://remote.example/notes/1';
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/1',
			objectId: $remoteObjectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'remote parent',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			audience: Visibility::Public,
		));
		$app = $this->app(
			remotePostRepository: $remotePosts,
			remoteActors: (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
				actorId: $actorId,
				keyId: $actorId . '#main-key',
				inboxUrl: $actorId . '/inbox',
				publicKeyPem: "-----BEGIN PUBLIC KEY-----\nfixture\n-----END PUBLIC KEY-----\n",
			)),
		);

		$reply = $this->createStatus($app, [
			'status' => 'a remote reply',
			'in_reply_to_id' => $remoteObjectId,
		])->decodedBody();

		// Mastodon clients resolve the thread through the canonical remote
		// object id, exactly like a reply authored on the remote instance.
		self::assertSame($remoteObjectId, $reply['in_reply_to_id']);
		self::assertSame($actorId, $reply['in_reply_to_account_id']);
	}

	public function testAPrivateStatusIsNotPubliclyReadable(): void
	{
		$app = $this->app();
		$status = $this->createStatus($app, [
			'status' => 'followers only',
			'visibility' => 'private',
		])->decodedBody();

		self::assertSame(404, $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
		))->status);
		self::assertSame(200, $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'alice',
		))->status);
		self::assertCount(0, $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/public',
		))->decodedBody());
	}

	public function testPollVotePersistsChoicesAndProjectsTheViewerState(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, [
			'status' => 'Choose two',
			'poll' => [
				'options' => ['A', 'B', 'C'],
				'expires_in' => '3600',
				'multiple' => 'true',
			],
		])->decodedBody();
		$pollId = $status['poll']['id'];

		$response = $this->votePoll($app, $pollId, [0, 2], userId: 'bob');
		self::assertSame(200, $response->status);
		$poll = $response->decodedBody();
		self::assertTrue($poll['voted']);
		self::assertSame([0, 2], $poll['own_votes']);
		self::assertSame(2, $poll['votes_count']);
		self::assertSame(1, $poll['voters_count']);
		self::assertSame([
			['title' => 'A', 'votes_count' => 1],
			['title' => 'B', 'votes_count' => 0],
			['title' => 'C', 'votes_count' => 1],
		], $poll['options']);

		$viewer = $this->showPoll($app, $pollId, userId: 'bob');
		self::assertSame($poll, $viewer->decodedBody());

		$owner = $this->showPoll($app, $pollId, userId: 'alice');
		self::assertFalse($owner->decodedBody()['voted']);
		self::assertSame([], $owner->decodedBody()['own_votes']);
		self::assertSame(2, $owner->decodedBody()['votes_count']);

		$anonymous = $this->showPoll($app, $pollId);
		self::assertFalse($anonymous->decodedBody()['voted']);
		self::assertSame(2, $anonymous->decodedBody()['votes_count']);

		$statusRead = $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'bob',
		));
		self::assertSame($poll, $statusRead->decodedBody()['poll']);
	}

	public function testARemoteQuestionStatusCarriesItsPoll(): void
	{
		$pollId = 'https://remote.example/questions/77';
		$actorId = 'https://remote.example/users/bob';
		$polls = new InMemoryRemotePollRepository();
		$polls->upsert(new RemotePoll(
			objectId: $pollId,
			actorId: $actorId,
			activityId: 'https://remote.example/activities/77',
			title: 'Pick one',
			options: [new RemotePollOption('Yes'), new RemotePollOption('No', 2)],
			multiple: false,
			endsAt: $this->clock->now()->modify('+1 hour'),
			closedAt: null,
			votersCount: 2,
			updatedAt: $this->clock->now(),
		));
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-remote-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/77',
			objectId: $pollId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'Pick one',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			objectType: RemoteObjectType::Question,
		));
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
			remotePollRepository: $polls,
		);

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $timeline->status);
		$status = $timeline->decodedBody()[0];
		self::assertSame($pollId, $status['id']);
		self::assertNotNull($status['poll']);
		self::assertSame($pollId, $status['poll']['id']);
		self::assertSame(2, $status['poll']['votes_count']);
		self::assertSame([
			['title' => 'Yes', 'votes_count' => 0],
			['title' => 'No', 'votes_count' => 2],
		], $status['poll']['options']);
	}

	public function testARemoteStatusCountsItsStoredReplies(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-remote-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/parent-1',
			objectId: 'https://remote.example/notes/parent-1',
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'the parent',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		foreach (['reply-a', 'reply-b'] as $index => $suffix) {
			$remotePosts->insert(new RemotePost(
				activityId: 'https://remote.example/activities/' . $suffix,
				objectId: 'https://remote.example/notes/' . $suffix,
				actorId: $actorId,
				kind: RemotePostKind::Post,
				content: 'reply ' . $suffix,
				contentWarning: null,
				publishedAt: $this->clock->now()->modify('+' . ($index + 1) . ' seconds'),
				objectAuthorId: $actorId,
				inReplyToId: 'https://remote.example/notes/parent-1',
			));
		}
		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);
		$this->showCounts($app, 'alice');

		$timeline = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $timeline->status);

		$byId = [];
		foreach ($timeline->decodedBody() as $entry) {
			$byId[$entry['id']] = $entry;
		}

		self::assertSame(2, $byId['https://remote.example/notes/parent-1']['replies_count']);
	}

	public function testARemoteQuoteStatusEmbedsTheQuotedObjectWhenReadable(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$otherActorId = 'https://remote.example/users/carol';
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-remote-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/quoted-1',
			objectId: 'https://remote.example/notes/quoted-1',
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'the quoted remote post',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/quote-1',
			objectId: 'https://remote.example/notes/quote-1',
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'quoting it',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+1 second'),
			objectAuthorId: $actorId,
			quotedObjectId: 'https://remote.example/notes/quoted-1',
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/hidden-quote-1',
			objectId: 'https://remote.example/notes/hidden-quote-1',
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'quoting a stranger',
			contentWarning: null,
			publishedAt: $this->clock->now()->modify('+2 seconds'),
			objectAuthorId: $actorId,
			quotedObjectId: 'https://remote.example/notes/unfollowed-1',
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/unfollowed-1',
			objectId: 'https://remote.example/notes/unfollowed-1',
			actorId: $otherActorId,
			kind: RemotePostKind::Post,
			content: 'not followed',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $otherActorId,
		));
		$remoteApp = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
		);

		$timeline = $remoteApp->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/timelines/home',
			userId: 'alice',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $timeline->status);
		$byId = [];
		foreach ($timeline->decodedBody() as $entry) {
			$byId[$entry['id']] = $entry;
		}

		$quote = $byId['https://remote.example/notes/quote-1'];
		self::assertSame('accepted', $quote['quote']['state']);
		self::assertStringContainsString(
			'the quoted remote post',
			(string) $quote['quote']['quoted_status']['content'],
		);

		$hidden = $byId['https://remote.example/notes/hidden-quote-1'];
		self::assertSame('unauthorized', $hidden['quote']['state']);
		self::assertNull($hidden['quote']['quoted_status']);
	}

	public function testImportedRemotePollsCanBeReadAndVotedThroughMastodonApi(): void
	{
		$pollId = 'https://remote.example/questions/42';
		$polls = new InMemoryRemotePollRepository();
		$polls->upsert(new RemotePoll(
			objectId: $pollId,
			actorId: 'https://remote.example/users/bob',
			activityId: 'https://remote.example/activities/42',
			title: 'A remote question',
			options: [new RemotePollOption('Yes'), new RemotePollOption('No', 3)],
			multiple: false,
			endsAt: $this->clock->now()->modify('+1 hour'),
			closedAt: null,
			votersCount: 3,
			updatedAt: $this->clock->now(),
		));
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-remote-bob',
			localUserId: 'alice',
			actorId: 'https://remote.example/users/bob',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], json_encode([
			'id' => 'https://remote.example/users/bob',
			'inbox' => 'https://remote.example/users/bob/inbox',
		], JSON_THROW_ON_ERROR)));
		$app = $this->app(httpClient: $http, remotePollRepository: $polls, followingRepository: $following);

		self::assertSame(404, $this->showPoll($app, $pollId)->status);
		$read = $this->showPoll($app, $pollId, userId: 'alice');
		self::assertSame(200, $read->status);
		self::assertSame($pollId, $read->decodedBody()['id']);
		self::assertSame(3, $read->decodedBody()['votes_count']);
		self::assertSame([
			['title' => 'Yes', 'votes_count' => 0],
			['title' => 'No', 'votes_count' => 3],
		], $read->decodedBody()['options']);

		$vote = $this->votePoll($app, $pollId, ['0'], userId: 'alice');
		self::assertSame(200, $vote->status);
		self::assertSame([0], $vote->decodedBody()['own_votes']);
		self::assertTrue($vote->decodedBody()['voted']);
		self::assertSame(1, count($http->requests));
	}

	public function testAnIdenticalPollVoteIsIdempotentButADifferentSecondVoteIsRejected(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, [
			'status' => 'One choice',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
			],
		])->decodedBody();
		$pollId = $status['poll']['id'];

		$first = $this->votePoll($app, $pollId, [1], userId: 'bob');
		$second = $this->votePoll($app, $pollId, ['1'], userId: 'bob');
		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		self::assertSame(200, $second->status);
		self::assertSame(1, $second->decodedBody()['votes_count']);
		self::assertSame(1, $second->decodedBody()['voters_count']);
		self::assertSame([1], $second->decodedBody()['own_votes']);

		$different = $this->votePoll($app, $pollId, [0], userId: 'bob');
		self::assertSame(422, $different->status);
		self::assertSame('already_voted', $different->decodedBody()['error']['code']);
		self::assertSame(1, $this->showPoll($app, $pollId)->decodedBody()['votes_count']);
	}

	public function testPollVoteValidatesChoiceShapeAndTheSingleChoiceRule(): void
	{
		$app = $this->app();
		$status = $this->createStatus($app, [
			'status' => 'One choice',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
			],
		])->decodedBody();
		$pollId = $status['poll']['id'];

		foreach ([[], [0, 1], [2], ['not-a-number'], [0, 0]] as $choices) {
			$response = $this->votePoll($app, $pollId, $choices, userId: 'alice');
			self::assertSame(422, $response->status);
			self::assertSame('validation_failed', $response->decodedBody()['error']['code']);
		}

		self::assertSame(0, $this->showPoll($app, $pollId)->decodedBody()['votes_count']);
	}

	public function testPollVoteAcceptsJsonAndRequiresAnActiveUnexpiredPoll(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, [
			'status' => 'Expires',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '300',
				'multiple' => 'true',
			],
		])->decodedBody();
		$pollId = $status['poll']['id'];

		$response = $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/polls/' . rawurlencode($pollId) . '/votes',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['choices' => [0]], JSON_THROW_ON_ERROR),
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $response->status);
		self::assertSame([0], $response->decodedBody()['own_votes']);

		$this->clock->advance(300);
		$ended = $this->votePoll($app, $pollId, [1], userId: 'alice');
		self::assertSame(422, $ended->status);
		self::assertSame('poll_ended', $ended->decodedBody()['error']['code']);
		self::assertSame(1, $this->showPoll($app, $pollId)->decodedBody()['votes_count']);
	}

	public function testPollVoteAndReadRespectVisibilityAndMissingPollIds(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$status = $this->createStatus($app, [
			'status' => 'Private poll',
			'visibility' => 'private',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
			],
		])->decodedBody();
		$pollId = $status['poll']['id'];

		self::assertSame(404, $this->votePoll($app, $pollId, [0], userId: 'bob')->status);
		self::assertSame(404, $this->showPoll($app, $pollId)->status);
		self::assertSame(200, $this->showPoll($app, $pollId, userId: 'alice')->status);

		self::assertSame(404, $this->showPoll($app, 'poll-missing')->status);
		self::assertSame(404, $this->votePoll($app, 'poll-missing', [0])->status);
		self::assertSame(404, $this->showPoll($app, 'not-a-poll')->status);
	}

	public function testPollVoteRequiresAuthTheWriteScopeAndTheFeatureFlag(): void
	{
		$app = $this->app();
		$status = $this->createStatus($app, [
			'status' => 'Protected poll',
			'poll' => [
				'options' => ['Yes', 'No'],
				'expires_in' => '3600',
			],
		])->decodedBody();
		$pollId = $status['poll']['id'];

		self::assertSame(401, $this->votePoll($app, $pollId, [0], userId: null)->status);
		self::assertSame(403, $this->votePoll($app, $pollId, [0], scopes: ['read:statuses'])->status);
		self::assertSame(200, $this->showPoll($app, $pollId)->status);

		$disabled = $this->app(enabled: false);
		self::assertSame(404, $this->showPoll($disabled, $pollId)->status);
		self::assertSame(404, $this->votePoll($disabled, $pollId, [0])->status);
		self::assertSame(404, $this->votePoll($disabled, $pollId, [0], userId: null)->status);
	}

	/**
	 * @param array<string, string> $query
	 * @param list<string> $scopes
	 */
	private function search(
		Application $app,
		array $query,
		array $scopes = ['read:search'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: $prefix . '/search',
			query: $query,
			userId: $userId,
			scopes: $scopes,
		));
	}

	public function testReblogAndUnreblogAreIdempotentAndProjected(): void
	{
		$boosts = new InMemoryBoostRepository();
		$app = $this->app(actors: ['alice', 'bob'], boosts: $boosts);
		$this->showCounts($app, 'alice', 'bob');
		$status = $this->createStatus($app, ['status' => 'boost me'])->decodedBody();

		$first = $app->handle(new Request(
			'POST',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/reblog',
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $first->status, json_encode($first->decodedBody()));
		$boost = $first->decodedBody();
		self::assertSame('bob', $boost['account']['id']);
		self::assertSame($status['id'], $boost['reblog']['id']);
		self::assertSame(0, $boost['reblogs_count']);
		self::assertSame(1, $boosts->countForPost($status['id']));

		$again = $app->handle(new Request(
			'POST',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/reblog',
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame($boost['id'], $again->decodedBody()['id']);
		self::assertSame(1, $boosts->countForPost($status['id']));

		$original = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'],
			userId: 'bob',
		));
		self::assertTrue($original->decodedBody()['reblogged']);
		self::assertSame(1, $original->decodedBody()['reblogs_count']);

		$byBoostId = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($boost['id']),
		));
		self::assertSame(200, $byBoostId->status);
		self::assertSame($status['id'], $byBoostId->decodedBody()['reblog']['id']);

		$notification = $this->notifications($app, ['types' => ['reblog']]);
		self::assertSame(200, $notification->status);
		self::assertSame('reblog', $notification->decodedBody()[0]['type']);
		self::assertSame('bob', $notification->decodedBody()[0]['account']['id']);

		$unreblog = $app->handle(new Request(
			'POST',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/unreblog',
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $unreblog->status);
		self::assertFalse($unreblog->decodedBody()['reblogged']);
		self::assertSame(0, $unreblog->decodedBody()['reblogs_count']);
		self::assertSame(0, $boosts->countForPost($status['id']));
	}

	public function testStatusContextProjectsAncestorsRepliesAndCounts(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$parent = $this->createStatus($app, ['status' => 'parent'])->decodedBody();
		$reply = $this->createStatus($app, [
			'status' => 'reply',
			'in_reply_to_id' => $parent['id'],
		], userId: 'bob')->decodedBody();
		$child = $this->createStatus($app, [
			'status' => 'child',
			'in_reply_to_id' => $reply['id'],
		], userId: 'carol')->decodedBody();

		$context = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $parent['id'] . '/context',
		));
		self::assertSame(200, $context->status);
		self::assertSame([], $context->decodedBody()['ancestors']);
		self::assertSame([$reply['id'], $child['id']], array_column($context->decodedBody()['descendants'], 'id'));

		$childContext = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $child['id'] . '/context',
		));
		self::assertSame([$parent['id'], $reply['id']], array_column($childContext->decodedBody()['ancestors'], 'id'));
		self::assertSame([], $childContext->decodedBody()['descendants']);

		$parentView = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $parent['id'],
		));
		self::assertSame(1, $parentView->decodedBody()['replies_count']);

		$notification = $this->notifications($app, ['types' => ['mention']]);
		self::assertSame('mention', $notification->decodedBody()[0]['type']);
		self::assertSame($reply['id'], $notification->decodedBody()[0]['status']['id']);
	}

	public function testStatusRebloggersListsLocalAndRemoteBoosters(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(actors: ['alice', 'bob', 'carol'], remotePostRepository: $remotePosts);
		$status = $this->createStatus($app, ['status' => 'boost me'])->decodedBody();

		$reblog = $app->handle(new Request(
			'POST',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/reblog',
			userId: 'bob',
			scopes: ['write:statuses'],
		));
		self::assertSame(200, $reblog->status, $reblog->body);

		$objectId = 'https://social.example/api/v1/posts/' . $status['id'];
		foreach ([
			['announce-1', 'https://remote.example/users/dave', '-2 hours'],
			['announce-2', 'https://remote.example/users/erin', '+1 hour'],
		] as [$activityId, $actorId, $offset]) {
			$remotePosts->insert(new RemotePost(
				activityId: $activityId,
				objectId: $objectId,
				actorId: $actorId,
				kind: RemotePostKind::Boost,
				content: '',
				contentWarning: null,
				publishedAt: $this->clock->now()->modify($offset),
				objectAuthorId: 'alice',
			));
		}

		$list = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/rebloggers',
		));
		self::assertSame(200, $list->status, $list->body);
		$accounts = $list->decodedBody();
		self::assertSame(
			['https://remote.example/users/erin', 'bob', 'https://remote.example/users/dave'],
			array_column($accounts, 'id'),
		);
		self::assertSame('erin@remote.example', $accounts[0]['acct']);

		$limited = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . $status['id'] . '/rebloggers',
			query: ['limit' => '1'],
		));
		self::assertCount(1, $limited->decodedBody());
		self::assertSame('https://remote.example/users/erin', $limited->decodedBody()[0]['id']);

		$unknown = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/statuses/missing/rebloggers',
		));
		self::assertSame(404, $unknown->status);
	}

	public function testMarkersRoundTripThroughTheMastodonShape(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);

		$empty = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/markers',
			userId: 'alice',
		));
		self::assertSame(200, $empty->status, $empty->body);
		self::assertSame(
			['home' => null, 'notifications' => null, 'favourites' => null],
			array_map(
				static fn (array $marker): ?string => $marker['last_read_id'],
				$empty->decodedBody(),
			),
		);

		$updated = $app->handle(new Request(
			'PUT',
			MastodonApiConfig::DEFAULT_PREFIX . '/markers',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'home' => ['last_read_id' => 'status-123'],
				'notifications' => ['last_read_id' => 'notification-9'],
				'unknown_feed' => ['last_read_id' => 'ignored'],
			], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(200, $updated->status, $updated->body);
		self::assertSame('status-123', $updated->decodedBody()['home']['last_read_id']);
		self::assertSame('notification-9', $updated->decodedBody()['notifications']['last_read_id']);
		self::assertNull($updated->decodedBody()['favourites']['last_read_id']);

		// The native marker route sees the same anchors.
		$native = $app->handle(new Request('GET', '/api/v1/markers/home', userId: 'alice'));
		self::assertSame('status-123', $native->decodedBody()['marker']['anchor_post_id']);

		$cleared = $app->handle(new Request(
			'PUT',
			MastodonApiConfig::DEFAULT_PREFIX . '/markers',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['notifications' => ['last_read_id' => null]], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertNull($cleared->decodedBody()['notifications']['last_read_id']);
		self::assertSame('status-123', $cleared->decodedBody()['home']['last_read_id']);

		$bad = $app->handle(new Request(
			'PUT',
			MastodonApiConfig::DEFAULT_PREFIX . '/markers',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['home' => 'status-1'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(422, $bad->status);

		// Another account's markers stay isolated.
		$other = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/markers',
			userId: 'bob',
		));
		self::assertNull($other->decodedBody()['home']['last_read_id']);
	}

	public function testEditingAStatusChangesTheTextAndTheSpoiler(): void
	{
		$app = $this->app();
		$created = $this->createStatus($app, ['status' => 'first']);
		$id = (string) $created->decodedBody()['id'];

		$edited = $this->editStatus($app, $id, ['status' => 'second', 'spoiler_text' => 'cw']);

		self::assertSame(200, $edited->status);
		self::assertSame($id, $edited->decodedBody()['id']);
		self::assertArrayHasKey('edited_at', $edited->decodedBody());
		self::assertNotNull($edited->decodedBody()['edited_at']);

		$post = $app->handle(new Request('GET', '/api/v1/posts/' . $id))->decodedBody()['post'];
		self::assertSame('second', $post['content']);
		self::assertSame('cw', $post['content_warning']);
		self::assertSame(2, $post['revision']);
	}

	public function testSensitiveWithoutASpoilerGetsADefaultWarning(): void
	{
		$app = $this->app();
		$id = (string) $this->createStatus($app, ['status' => 'first'])->decodedBody()['id'];

		$edited = $this->editStatus($app, $id, ['status' => 'second', 'sensitive' => '1']);

		self::assertSame(200, $edited->status);
		$post = $app->handle(new Request('GET', '/api/v1/posts/' . $id))->decodedBody()['post'];
		self::assertSame('Sensitive', $post['content_warning']);
	}

	public function testEditingAnotherAccountsStatusIsNotFound(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$id = (string) $this->createStatus($app, ['status' => 'first'])->decodedBody()['id'];

		$response = $this->editStatus($app, $id, ['status' => 'hijacked'], userId: 'bob');

		self::assertSame(404, $response->status);
		self::assertSame('not_found', $response->decodedBody()['error']['code']);
		$post = $app->handle(new Request('GET', '/api/v1/posts/' . $id))->decodedBody()['post'];
		self::assertSame('first', $post['content']);
	}

	public function testEditingAnUnknownStatusIsNotFound(): void
	{
		$response = $this->editStatus($this->app(), 'does-not-exist', ['status' => 'text']);

		self::assertSame(404, $response->status);
		self::assertSame('not_found', $response->decodedBody()['error']['code']);
	}

	public function testAStatusEditWithoutTextIsRefused(): void
	{
		$app = $this->app();
		$id = (string) $this->createStatus($app, ['status' => 'first'])->decodedBody()['id'];

		$response = $this->editStatus($app, $id, []);

		self::assertSame(422, $response->status);
		self::assertSame('validation_failed', $response->decodedBody()['error']['code']);
	}

	public function testAStatusEditNeedsTheWriteScope(): void
	{
		$app = $this->app();
		$id = (string) $this->createStatus($app, ['status' => 'first'])->decodedBody()['id'];

		$response = $this->editStatus($app, $id, ['status' => 'second'], scopes: ['read:statuses']);

		self::assertSame(403, $response->status);
		self::assertSame('insufficient_scope', $response->decodedBody()['error']['code']);
	}

	/**
	 * Turns the hide-counts default off for the given readers so a test can
	 * assert the real engagement numbers; the hidden-by-default behaviour
	 * has its own coverage.
	 */
	private function showCounts(Application $app, string ...$userIds): void
	{
		foreach ($userIds as $userId) {
			$response = $app->handle(new Request(
				'PUT',
				'/api/v1/preferences',
				headers: ['Content-Type' => 'application/json'],
				body: '{"hide_counts":false}',
				userId: $userId,
			));
			self::assertSame(200, $response->status);
		}
	}

	private function app(
		bool $enabled = true,
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
		?InMemoryAttachmentRepository $attachments = null,
		?InMemoryBlobStore $blobs = null,
		?FavouriteRepository $favourites = null,
		?BoostRepository $boosts = null,
		?BookmarkRepository $bookmarks = null,
		?NotificationRepository $notificationRepository = null,
		?array $actors = ['alice'],
		?string $instanceUrl = 'https://social.example',
		array $instanceConfig = [],
		?FollowingRepository $followingRepository = null,
		?RemoteActorFetcher $remoteActors = null,
		?HttpClient $httpClient = null,
		?RsaKeyPair $signingKey = null,
		?InMemoryInboundBlockRepository $inboundBlocks = null,
		?InMemoryRemotePollRepository $remotePollRepository = null,
		?RemotePostRepository $remotePostRepository = null,
		?RemoteActorSearch $remoteActorSearch = null,
		?BlockRepository $blockRepository = null,
		?HiddenDomainRepository $hiddenDomainRepository = null,
		?RemotePostImporter $remotePostImporter = null,
		?LocalActorProfileProvider $localProfiles = null,
	): Application {
		$config = array_merge([
			'instance.name' => 'Aloha Social',
			'mastodon.api' => $enabled ? 'true' : 'false',
			'mastodon.prefix' => $prefix,
		], $instanceConfig);
		if ($instanceUrl !== null) {
			$config['instance.url'] = $instanceUrl;
		}

		return Application::inMemory(
			clock: $this->clock,
			httpClient: $httpClient,
			signingKey: $signingKey,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => $config]),
			attachmentRepository: $attachments,
			favouriteRepository: $favourites,
			boostRepository: $boosts,
			bookmarkRepository: $bookmarks,
			notificationRepository: $notificationRepository,
			blobStore: $blobs,
			localActors: $actors === null ? null : new InMemoryActorDirectory($actors),
			followingRepository: $followingRepository,
			remoteActors: $remoteActors,
			inboundBlocks: $inboundBlocks,
			remotePollRepository: $remotePollRepository,
			remotePostRepository: $remotePostRepository,
			remoteActorSearch: $remoteActorSearch,
			blockRepository: $blockRepository,
			hiddenDomainRepository: $hiddenDomainRepository,
			remotePostImporter: $remotePostImporter,
			localProfiles: $localProfiles,
		);
	}

	/**
	 * @param array<string, string> $fields
	 * @param list<string>          $scopes
	 */
	private function muteAccount(
		Application $app,
		string $targetId,
		string $action = 'mute',
		array $fields = [],
		array $scopes = ['write:mutes'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/' . rawurlencode($targetId) . '/' . $action,
			headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: http_build_query($fields),
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $query
	 * @param list<string>          $scopes
	 */
	private function mutes(
		Application $app,
		array $query = [],
		array $scopes = ['read:mutes'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/mutes',
			query: $query,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $fields
	 * @param list<string>          $scopes
	 */
	private function blockAccount(
		Application $app,
		string $targetId,
		string $action = 'block',
		array $fields = [],
		array $scopes = ['write:blocks'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/' . rawurlencode($targetId) . '/' . $action,
			headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: http_build_query($fields),
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $query
	 * @param list<string>          $scopes
	 */
	private function blocks(
		Application $app,
		array $query = [],
		array $scopes = ['read:blocks'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/blocks',
			query: $query,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param list<string>         $scopes
	 */
	private function updateCredentials(
		Application $app,
		array $fields,
		array $scopes = ['write:accounts'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'PUT',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/accounts/update_credentials',
			headers: ['Content-Type' => 'application/json'],
			body: (string) json_encode($fields),
			userId: $userId,
			scopes: $scopes,
		));
	}

	private function followAccount(
		Application $app,
		string $targetId,
		string $action = 'follow',
		array $scopes = ['write:follows'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: $prefix . '/accounts/' . rawurlencode($targetId) . '/' . $action,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param string|list<string> $ids
	 */
	private function relationships(
		Application $app,
		string|array $ids,
		array $scopes = ['read:follows'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: $prefix . '/accounts/relationships',
			query: ['id' => $ids],
			userId: $userId,
			scopes: $scopes,
		));
	}

	private function updateMedia(
		Application $app,
		string $mediaId,
		array $fields,
		array $scopes = ['write:media'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'PUT',
			path: $prefix . '/media/' . rawurlencode($mediaId),
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($fields, JSON_THROW_ON_ERROR),
			userId: $userId,
			scopes: $scopes,
		));
	}

	private function deleteMedia(
		Application $app,
		string $mediaId,
		array $scopes = ['write:media'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'DELETE',
			path: $prefix . '/media/' . rawurlencode($mediaId),
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, mixed> $query
	 * @param list<string>         $scopes
	 * @param string               $prefix compatibility prefix to target
	 */
	private function notifications(
		Application $app,
		array $query = [],
		array $scopes = ['read:notifications'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: $prefix . '/notifications',
			query: $query,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, mixed> $query
	 * @param list<string>         $scopes
	 */
	private function unreadCount(
		Application $app,
		array $query = [],
		array $scopes = ['read:notifications'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/notifications/unread_count',
			query: $query,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param list<string> $scopes
	 */
	private function dismissNotification(
		Application $app,
		string $id,
		array $scopes = ['write:notifications'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/notifications/' . rawurlencode($id) . '/dismiss',
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param list<string> $scopes
	 */
	private function clearNotifications(
		Application $app,
		array $scopes = ['write:notifications'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/notifications/clear',
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $headers
	 * @param list<string>          $scopes
	 * @param string                $prefix  compatibility prefix to target
	 */
	private function favourite(
		Application $app,
		string $postId,
		string $action = 'favourite',
		array $scopes = ['write:favourites'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: $prefix . '/statuses/' . rawurlencode($postId) . '/' . $action,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $headers
	 * @param list<string>          $scopes
	 * @param string                $prefix  compatibility prefix to target
	 */
	private function bookmark(
		Application $app,
		string $postId,
		string $action = 'bookmark',
		array $scopes = ['write:bookmarks'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($postId) . '/' . $action,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $query
	 * @param list<string>          $scopes
	 */
	private function bookmarks(
		Application $app,
		array $query = [],
		array $scopes = ['read:bookmarks'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/bookmarks',
			query: $query,
			userId: $userId,
			scopes: $scopes,
		));
	}

	private function upload(
		Application $app,
		?string $bytes,
		?string $description = null,
		array $headers = [],
		array $scopes = ['write:media'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		$boundary = '----AlohaSocialMastodon' . bin2hex(random_bytes(8));
		$body = '';

		if ($description !== null) {
			$body .= '--' . $boundary . "\r\n"
				. "Content-Disposition: form-data; name=\"description\"\r\n\r\n"
				. $description . "\r\n";
		}

		if ($bytes !== null) {
			$body .= '--' . $boundary . "\r\n"
				. "Content-Disposition: form-data; name=\"file\"; filename=\"upload.png\"\r\n"
				. "Content-Type: image/png\r\n\r\n"
				. $bytes . "\r\n";
		}

		$body .= '--' . $boundary . "--\r\n";

		return $app->handle(new Request(
			method: 'POST',
			path: $prefix . '/media',
			headers: array_merge(['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $headers),
			body: $body,
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, mixed>  $fields
	 * @param array<string, string> $headers
	 */
	private function png(): string
	{
		$image = imagecreatetruecolor(32, 32);
		self::assertNotFalse($image);
		$color = imagecolorallocate($image, 20, 120, 200);
		imagefill($image, 0, 0, $color);

		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();

		self::assertIsString($bytes);

		return $bytes;
	}

	/**
	 * @param list<int|string> $choices
	 * @param list<string> $scopes
	 */
	private function votePoll(
		Application $app,
		string $pollId,
		array $choices,
		array $scopes = ['write:statuses'],
		?string $userId = 'alice',
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: $prefix . '/polls/' . rawurlencode($pollId) . '/votes',
			headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: http_build_query(['choices' => $choices]),
			userId: $userId,
			scopes: $scopes,
		));
	}

	private function showPoll(
		Application $app,
		string $pollId,
		array $scopes = [],
		?string $userId = null,
		string $prefix = MastodonApiConfig::DEFAULT_PREFIX,
	): Response {
		return $app->handle(new Request(
			method: 'GET',
			path: $prefix . '/polls/' . rawurlencode($pollId),
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed> $query
	 * @param list<string>         $scopes
	 */
	private function listRequest(
		Application $app,
		string $method,
		string $path,
		array $fields = [],
		array $query = [],
		array $scopes = ['read:lists'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: $method,
			path: MastodonApiConfig::DEFAULT_PREFIX . $path,
			query: $query,
			headers: $fields === [] ? [] : ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: $fields === [] ? '' : http_build_query($fields),
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, string> $fields
	 * @param list<string>          $scopes
	 */
	private function editStatus(
		Application $app,
		string $statusId,
		array $fields,
		array $scopes = ['write:statuses'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'PUT',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses/' . rawurlencode($statusId),
			headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: http_build_query($fields),
			userId: $userId,
			scopes: $scopes,
		));
	}

	private function createStatus(
		Application $app,
		array $fields,
		array $headers = [],
		array $scopes = ['write:statuses'],
		?string $userId = 'alice',
	): Response {
		return $app->handle(new Request(
			method: 'POST',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/statuses',
			headers: array_merge(['Content-Type' => 'application/x-www-form-urlencoded'], $headers),
			body: http_build_query($fields),
			userId: $userId,
			scopes: $scopes,
		));
	}
}

/** @internal Exact-lookup fake for Mastodon search route tests. */
final class FakeMastodonRemoteActorSearch implements RemoteActorSearch
{
	/** @var list<string> */
	public array $lookups = [];

	public function __construct(
		private readonly ?RemoteActorProfile $profile,
		private readonly ?string $failure = null,
	) {
	}

	public function lookup(RemoteHandle $handle): ?RemoteActorProfile
	{
		$this->lookups[] = $handle->normalized();
		if ($this->failure !== null) {
			throw new RemoteSearchException($this->failure, 'Remote lookup fixture failed.');
		}

		return $this->profile;
	}
}

/**
 * @internal Bounded-import fake for Mastodon search resolve tests: stores the
 *         object it is asked for, the way a host fetcher would cache it.
 */
final class FakeMastodonRemotePostImporter implements RemotePostImporter
{
	public int $calls = 0;

	public function __construct(
		private readonly InMemoryRemotePostRepository $posts,
		private readonly string $actorId = 'https://remote.example/users/carol',
		private readonly Visibility $audience = Visibility::Public,
	) {
	}

	public function ensure(string $objectId): ?RemotePost
	{
		++$this->calls;
		$existing = $this->posts->findPostByObjectId($objectId);
		if ($existing !== null) {
			return $existing;
		}

		$post = new RemotePost(
			activityId: 'https://remote.example/activities/' . substr($objectId, -8),
			objectId: $objectId,
			actorId: $this->actorId,
			kind: RemotePostKind::Post,
			content: 'imported remote status',
			contentWarning: null,
			publishedAt: new \DateTimeImmutable('2026-11-11T09:00:00Z'),
			objectAuthorId: $this->actorId,
			audience: $this->audience,
		);
		$this->posts->insert($post);

		return $post;
	}
}

/** @internal Delegating boost repository that counts per-id vs batch lookups. */
final class CountingBoostRepository implements BoostRepository, BatchBoostLookup
{
	public int $findCalls = 0;

	public int $batchCalls = 0;

	private readonly InMemoryBoostRepository $inner;

	public function __construct()
	{
		$this->inner = new InMemoryBoostRepository();
	}

	public function resetCounts(): void
	{
		$this->findCalls = 0;
		$this->batchCalls = 0;
	}

	public function insert(Boost $boost): void
	{
		$this->inner->insert($boost);
	}

	public function find(string $id): ?Boost
	{
		++$this->findCalls;

		return $this->inner->find($id);
	}

	public function findManyByIds(array $ids): array
	{
		++$this->batchCalls;

		return $this->inner->findManyByIds($ids);
	}

	public function findByUserAndPost(string $userId, string $postId): ?Boost
	{
		return $this->inner->findByUserAndPost($userId, $postId);
	}

	public function remove(string $userId, string $postId): bool
	{
		return $this->inner->remove($userId, $postId);
	}

	public function exists(string $userId, string $postId): bool
	{
		return $this->inner->exists($userId, $postId);
	}

	public function countForPost(string $postId): int
	{
		return $this->inner->countForPost($postId);
	}

	public function forPost(string $postId): array
	{
		return $this->inner->forPost($postId);
	}

	public function forPostPage(string $postId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		return $this->inner->forPostPage($postId, $limit, $before);
	}

	public function countsForPosts(array $postIds): array
	{
		return $this->inner->countsForPosts($postIds);
	}

	public function existsForPosts(string $userId, array $postIds): array
	{
		return $this->inner->existsForPosts($userId, $postIds);
	}

	public function timelineForUsers(array $userIds, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		return $this->inner->timelineForUsers($userIds, $limit, $before);
	}
}
