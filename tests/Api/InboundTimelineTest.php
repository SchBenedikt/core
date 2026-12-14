<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationRecordStatus;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Platform\Events\StreamEventDraft;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The real inbound path: a signed POST /inbox changes the remote-post store,
 * and a later authenticated home-timeline read returns the change.
 *
 * The assertions deliberately go through the HTTP boundary instead of calling
 * the repositories directly; that is what proves the wiring, not just the
 * individual methods.
 */
final class InboundTimelineTest extends TestCase
{
	private const BOB = 'https://remote.example/users/bob';

	private const BOB_KEY = 'https://remote.example/users/bob#main-key';

	private const BOB_INBOX = 'https://remote.example/users/bob/inbox';

	private const NOTE_1 = 'https://remote.example/notes/1';

	private const NOTE_2 = 'https://remote.example/notes/2';

	private const NOTE_3 = 'https://remote.example/notes/3';

	private const CAROL = 'https://remote.example/users/carol';

	private const CAROL_KEY = 'https://remote.example/users/carol#main-key';

	private const CAROL_INBOX = 'https://remote.example/users/carol/inbox';

	private static RsaKeyPair $remoteKey;

	private static RsaKeyPair $carolKey;

	private static RsaKeyPair $localKey;

	private FrozenClock $clock;

	private FakeHttpClient $http;

	private InMemoryFollowingRepository $following;

	public static function setUpBeforeClass(): void
	{
		self::$remoteKey = RsaKeyPair::generate();
		self::$carolKey = RsaKeyPair::generate();
		self::$localKey = RsaKeyPair::generate();
	}

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->http = new FakeHttpClient();
		$this->following = new InMemoryFollowingRepository();
		$this->follow('alice', self::BOB);
	}

	public function testCreateDeleteAndAnnounceReachTheFollowerTimeline(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first remote post',
			'2026-11-11T10:01:00Z',
		))->status);
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-2',
			self::NOTE_2,
			'second remote post',
			'2026-11-11T10:02:00Z',
		))->status);

		$feed = $this->feed($app);
		self::assertSame(200, $feed->status);
		self::assertSame(
			['https://remote.example/activities/create-2', 'https://remote.example/activities/create-1'],
			array_column($feed->decodedBody()['posts'], 'id'),
		);

		$duplicate = $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first remote post',
			'2026-11-11T10:01:00Z',
		));
		// An identical retry of a processed activity is an idempotent success.
		self::assertSame(202, $duplicate->status);
		self::assertCount(2, $this->feed($app)->decodedBody()['posts']);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-1',
			self::NOTE_1,
		))->status);

		$afterDelete = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $afterDelete);
		self::assertSame('https://remote.example/activities/create-2', $afterDelete[0]['id']);
		self::assertSame('second remote post', $afterDelete[0]['content']);

		self::assertSame(202, $this->deliver($app, $this->announce(
			'https://remote.example/activities/announce-1',
			self::NOTE_3,
			'boosted remote note',
			'2026-11-11T10:03:00Z',
		))->status);

		$withBoost = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(2, $withBoost);
		self::assertSame('https://remote.example/activities/announce-1', $withBoost[0]['id']);
		self::assertSame('boost', $withBoost[0]['kind']);
		self::assertSame(self::NOTE_3, $withBoost[0]['object_id']);
		self::assertSame(self::BOB, $withBoost[0]['boosted_by']);
		self::assertSame('boosted remote note', $withBoost[0]['content']);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-2',
			self::NOTE_2,
		))->status);

		$onlyBoost = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $onlyBoost);
		self::assertSame('boost', $onlyBoost[0]['kind']);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-announce',
			'https://remote.example/activities/announce-1',
		))->status);

		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	/**
	 * A followed actor boosts a note whose author nobody follows, so the
	 * boost is the only timeline entry for that object.
	 */
	private function appWithUnfollowedAuthorsPost(): Application
	{
		$app = $this->app();
		$localNoteId = $this->localPost($app, 'public');

		$carolReply = $this->create(
			'https://remote.example/activities/carol-reply',
			'https://remote.example/notes/carol-reply',
			'carol says hi',
			'2026-11-11T10:01:00Z',
			self::CAROL,
		);
		$carolReply['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliverCarol($app, $carolReply)->status);

		$announce = [
			'id' => 'https://remote.example/activities/announce-carol',
			'type' => 'Announce',
			'actor' => self::BOB,
			'published' => '2026-11-11T10:03:00Z',
			'object' => [
				'id' => 'https://remote.example/notes/carol-reply',
				'type' => 'Note',
				'attributedTo' => self::CAROL,
				'content' => 'carol says hi',
				'published' => '2026-11-11T10:01:00Z',
				'inReplyTo' => $localNoteId,
			],
		];
		self::assertSame(202, $this->deliver($app, $announce)->status);

		$boosts = array_values(array_filter(
			$this->feedWithReplies($app)->decodedBody()['posts'],
			static fn (array $post): bool => $post['kind'] === 'boost',
		));
		self::assertCount(1, $boosts);
		self::assertSame('carol says hi', $boosts[0]['content']);

		return $app;
	}

	public function testEditingARemotePostRefreshesItsBoostSnapshots(): void
	{
		$app = $this->appWithUnfollowedAuthorsPost();

		$update = $this->update(
			'https://remote.example/activities/carol-edit',
			'https://remote.example/notes/carol-reply',
			'carol edits',
			'2026-11-11T10:07:00Z',
		);
		$update['actor'] = self::CAROL;
		$update['object']['attributedTo'] = self::CAROL;
		self::assertSame(202, $this->deliverCarol($app, $update)->status);

		$boosts = array_values(array_filter(
			$this->feedWithReplies($app)->decodedBody()['posts'],
			static fn (array $post): bool => $post['kind'] === 'boost',
		));
		self::assertCount(1, $boosts);
		self::assertSame('carol edits', $boosts[0]['content']);
	}

	public function testDeletingARemotePostHidesItsBoosts(): void
	{
		$app = $this->appWithUnfollowedAuthorsPost();

		$delete = [
			'id' => 'https://remote.example/activities/carol-delete',
			'type' => 'Delete',
			'actor' => self::CAROL,
			'object' => [
				'id' => 'https://remote.example/notes/carol-reply',
				'type' => 'Tombstone',
			],
		];
		self::assertSame(202, $this->deliverCarol($app, $delete)->status);
		$kinds = array_column($this->feedWithReplies($app)->decodedBody()['posts'], 'kind');
		self::assertNotContains('boost', $kinds);
	}

	public function testDeletingARemotePostByActivityIdHidesItsBoosts(): void
	{
		$app = $this->appWithUnfollowedAuthorsPost();

		$delete = [
			'id' => 'https://remote.example/activities/carol-delete-activity',
			'type' => 'Delete',
			'actor' => self::CAROL,
			'object' => 'https://remote.example/activities/carol-reply',
		];
		self::assertSame(202, $this->deliverCarol($app, $delete)->status);
		$kinds = array_column($this->feedWithReplies($app)->decodedBody()['posts'], 'kind');
		self::assertNotContains('boost', $kinds);
	}

	public function testRemoteRepliesAndBoostsOfLocalPublicPostsCreateNotifications(): void
	{
		$app = $this->app();
		$local = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'local post', 'visibility' => 'public'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $local->status, $local->body);
		$localPostId = $local->decodedBody()['post']['id'];
		$localNoteId = 'https://localhost:8080/api/v1/posts/' . rawurlencode($localPostId);

		$reply = $this->create(
			'https://remote.example/activities/reply-to-local',
			'https://remote.example/notes/reply-to-local',
			'remote reply',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliver($app, $reply)->status);

		$boost = [
			'id' => 'https://remote.example/activities/boost-local',
			'type' => 'Announce',
			'actor' => self::BOB,
			'published' => '2026-11-11T10:02:00Z',
			'object' => $localNoteId,
		];
		self::assertSame(202, $this->deliver($app, $boost)->status);

		$page = $app->handle(new Request('GET', '/api/v1/notifications', userId: 'alice'));
		self::assertSame(200, $page->status);
		$notifications = $page->decodedBody()['notifications'];
		self::assertCount(2, $notifications);
		$byType = [];
		foreach ($notifications as $notification) {
			$byType[$notification['type']] = $notification;
			self::assertSame(self::BOB, $notification['actor_id']);
		}
		self::assertSame('https://remote.example/notes/reply-to-local', $byType['mention']['post_id']);
		self::assertSame($localPostId, $byType['reblog']['post_id']);
	}

	public function testRemoteBoostOfFollowersOnlyLocalPostDoesNotCreateNotification(): void
	{
		$app = $this->app();
		$local = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'private post', 'visibility' => 'followers'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $local->status, $local->body);
		$localNoteId = 'https://localhost:8080/api/v1/posts/' . rawurlencode($local->decodedBody()['post']['id']);
		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-private-local',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $localNoteId,
		])->status);

		self::assertSame([], $app->handle(new Request(
			'GET',
			'/api/v1/notifications',
			userId: 'alice',
		))->decodedBody()['notifications']);
	}

	public function testAHiddenDomainActorDoesNotNotifyButStillBoosts(): void
	{
		$hidden = new InMemoryHiddenDomainRepository();
		$hidden->save(new HiddenDomain('alice', 'remote.example', Time::parse('2026-11-11T09:00:00Z')));
		$app = $this->app(hiddenDomains: $hidden);
		$local = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'boost me'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $local->status, $local->body);
		$localNoteId = 'https://localhost:8080/api/v1/posts/' . rawurlencode($local->decodedBody()['post']['id']);
		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-hidden-domain',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $localNoteId,
		])->status);

		self::assertSame([], $app->handle(new Request(
			'GET',
			'/api/v1/notifications',
			userId: 'alice',
		))->decodedBody()['notifications']);
	}

	public function testAnAcceptedRemoteUpdatePublishesTheEditedObjectToTheHomeAudience(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->expects(self::exactly(2))->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);
		$create = $this->create(
			'https://remote.example/activities/create-streamed',
			self::NOTE_1,
			'original text',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		$update = $this->update(
			'https://remote.example/activities/update-streamed',
			self::NOTE_1,
			'edited text',
			'2026-11-11T10:02:00Z',
		);
		$update['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $update)->status);

		self::assertSame(['status.created', 'status.updated'], array_column($published, 'name'));
		self::assertSame(['status_id' => self::NOTE_1], $published[1]->payload);
		self::assertSame(['alice'], $published[1]->recipientIds);
		self::assertSame('edited text', $this->feed($app)->decodedBody()['posts'][0]['content']);
	}

	public function testADeletePublishesAStatusDeletedEventToTheHomeAudience(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		$create = $this->create(
			'https://remote.example/activities/create-deleted',
			self::NOTE_1,
			'deleted later',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-streamed',
			self::NOTE_1,
		))->status);

		self::assertSame(['status.created', 'status.deleted'], array_column($published, 'name'));
		$deleted = $published[1];
		self::assertSame(StreamAudience::Followers, $deleted->audience);
		self::assertSame(self::BOB, $deleted->actorId);
		self::assertSame(['status_id' => self::NOTE_1], $deleted->payload);
		self::assertSame(['alice'], $deleted->recipientIds);
		self::assertSame('2026-11-11T10:00:00Z', $deleted->occurredAt);
	}

	public function testADeleteNamingTheCreateActivityIdPublishesTheSameObjectDelete(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		$create = $this->create(
			'https://remote.example/activities/create-by-id',
			self::NOTE_1,
			'deleted by activity id',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/delete-by-id',
			'type' => 'Delete',
			'actor' => self::BOB,
			'object' => 'https://remote.example/activities/create-by-id',
		])->status);

		$deleted = array_values(array_filter(
			$published,
			static fn (StreamEventDraft $event): bool => $event->name === 'status.deleted',
		));
		self::assertCount(1, $deleted);
		self::assertSame(['status_id' => self::NOTE_1], $deleted[0]->payload);
	}

	public function testDeletingAPostAlsoPublishesDeletesForItsLiveBoosts(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		$create = $this->create(
			'https://remote.example/activities/create-boosted',
			self::NOTE_1,
			'boosted then deleted',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		$announce = $this->announce(
			'https://remote.example/activities/announce-boosted',
			self::NOTE_1,
			'boosted then deleted',
			'2026-11-11T10:02:00Z',
		);
		self::assertSame(202, $this->deliver($app, $announce)->status);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-boosted',
			self::NOTE_1,
		))->status);

		// The boost's engagement on the remote target is its own event,
		// between the boost create and the deletes.
		$names = array_column($published, 'name');
		self::assertSame(
			['status.created', 'status.created', 'status.interaction', 'status.deleted', 'status.deleted'],
			$names,
		);
		self::assertSame('boost', $published[2]->payload['kind']);
		self::assertSame(self::NOTE_1, $published[2]->payload['status_id']);
		// The post delete names the canonical object; the boost delete names
		// the Announce activity, matching what its create published.
		self::assertSame(['status_id' => self::NOTE_1], $published[3]->payload);
		self::assertSame(
			['status_id' => 'https://remote.example/activities/announce-boosted', 'object_id' => self::NOTE_1],
			$published[4]->payload,
		);
		self::assertSame(['alice'], $published[4]->recipientIds);
	}

	public function testAnAnnouncePublishesBoostLifecycleEvents(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		$announce = [
			'id' => 'https://remote.example/activities/announce-lifecycle',
			'type' => 'Announce',
			'actor' => self::BOB,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'published' => '2026-11-11T10:03:00Z',
			'object' => 'https://remote.example/notes/unknown-target',
		];
		self::assertSame(202, $this->deliver($app, $announce)->status);

		self::assertCount(1, $published);
		$created = $published[0];
		self::assertSame('status.created', $created->name);
		self::assertSame(StreamAudience::Followers, $created->audience);
		self::assertSame(self::BOB, $created->actorId);
		self::assertSame(
			['status_id' => 'https://remote.example/activities/announce-lifecycle', 'object_id' => 'https://remote.example/notes/unknown-target'],
			$created->payload,
		);
		self::assertSame(['alice'], $created->recipientIds);

		$undo = [
			'id' => 'https://remote.example/activities/undo-announce-lifecycle',
			'type' => 'Undo',
			'actor' => self::BOB,
			'object' => $announce,
		];
		self::assertSame(202, $this->deliver($app, $undo)->status);

		self::assertCount(2, $published);
		$deleted = $published[1];
		self::assertSame('status.deleted', $deleted->name);
		self::assertSame($created->payload, $deleted->payload);
		self::assertSame($created->recipientIds, $deleted->recipientIds);
	}

	public function testDeletingAnAnnounceActivityPublishesABoostDelete(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		$announce = [
			'id' => 'https://remote.example/activities/announce-deleted',
			'type' => 'Announce',
			'actor' => self::BOB,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => 'https://remote.example/notes/boost-target',
		];
		self::assertSame(202, $this->deliver($app, $announce)->status);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-announce',
			'https://remote.example/activities/announce-deleted',
		))->status);

		$deleted = array_values(array_filter(
			$published,
			static fn (StreamEventDraft $event): bool => $event->name === 'status.deleted',
		));
		self::assertCount(1, $deleted);
		self::assertSame(
			['status_id' => 'https://remote.example/activities/announce-deleted', 'object_id' => 'https://remote.example/notes/boost-target'],
			$deleted[0]->payload,
		);
	}

	public function testARemoteLikeOnALocalPostPublishesAnInteractionEvent(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);
		[$postId, $noteId] = $this->localPostWithId($app, 'public');

		$like = [
			'id' => 'https://remote.example/activities/like-local',
			'type' => 'Like',
			'actor' => self::BOB,
			'object' => $noteId,
		];
		self::assertSame(202, $this->deliver($app, $like)->status);

		$interactions = $this->interactions($published);
		self::assertCount(1, $interactions);
		$event = $interactions[0];
		self::assertSame(StreamAudience::Public, $event->audience);
		// The status owner is the draft actor; the reactor is payload.
		self::assertSame('alice', $event->actorId);
		self::assertSame(['alice'], $event->recipientIds);
		self::assertSame([
			'status_id' => $postId,
			'actor_id' => self::BOB,
			'kind' => 'like',
			'removed' => false,
			'emoji' => null,
		], $event->payload);

		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/undo-like-local',
			'type' => 'Undo',
			'actor' => self::BOB,
			'object' => $like,
		])->status);

		$interactions = $this->interactions($published);
		self::assertCount(2, $interactions);
		self::assertTrue($interactions[1]->payload['removed']);
		self::assertSame('like', $interactions[1]->payload['kind']);
	}

	public function testARemoteEmojiReactOnALocalPostPublishesAnInteractionEvent(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);
		[$postId, $noteId] = $this->localPostWithId($app, 'public');

		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/react-local',
			'type' => 'EmojiReact',
			'actor' => self::BOB,
			'object' => $noteId,
			'content' => '🎉',
		])->status);

		$interactions = $this->interactions($published);
		self::assertCount(1, $interactions);
		self::assertSame('emoji', $interactions[0]->payload['kind']);
		self::assertSame('🎉', $interactions[0]->payload['emoji']);
		self::assertSame($postId, $interactions[0]->payload['status_id']);
	}

	public function testARemoteReplyToALocalPostPublishesAnInteractionEvent(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);
		[$postId, $noteId] = $this->localPostWithId($app, 'public');

		$reply = $this->create(
			'https://remote.example/activities/reply-local',
			'https://remote.example/notes/reply-local',
			'a remote reply',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = ['type' => 'Link', 'href' => $noteId];
		self::assertSame(202, $this->deliver($app, $reply)->status);

		$interactions = $this->interactions($published);
		self::assertCount(1, $interactions);
		$event = $interactions[0];
		self::assertSame('reply', $event->payload['kind']);
		self::assertSame($postId, $event->payload['status_id']);
		self::assertSame(self::BOB, $event->payload['actor_id']);
		self::assertSame('alice', $event->actorId);
		self::assertSame(['alice'], $event->recipientIds);
	}

	public function testARemoteBoostOfALocalPostPublishesAnInteractionEvent(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);
		[$postId, $noteId] = $this->localPostWithId($app, 'public');

		$announce = [
			'id' => 'https://remote.example/activities/boost-local',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $noteId,
		];
		self::assertSame(202, $this->deliver($app, $announce)->status);

		$interactions = $this->interactions($published);
		self::assertCount(1, $interactions);
		$event = $interactions[0];
		self::assertSame('boost', $event->payload['kind']);
		self::assertSame($postId, $event->payload['status_id']);
		self::assertSame(self::BOB, $event->payload['actor_id']);
		self::assertFalse($event->payload['removed']);

		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/undo-boost-local',
			'type' => 'Undo',
			'actor' => self::BOB,
			'object' => $announce,
		])->status);

		$interactions = $this->interactions($published);
		self::assertCount(2, $interactions);
		self::assertTrue($interactions[1]->payload['removed']);
	}

	public function testARemoteBoostOfARemotePostPublishesAnInteractionEvent(): void
	{
		$this->following->insert(new FollowedActor(
			'f-carol',
			'alice',
			self::CAROL,
			self::CAROL_INBOX,
			Time::parse('2026-11-11T09:30:00Z'),
		));
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		$create = $this->create(
			'https://remote.example/activities/create-boost-target',
			self::NOTE_1,
			'boost target',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		$announce = [
			'id' => 'https://remote.example/activities/carol-boost',
			'type' => 'Announce',
			'actor' => self::CAROL,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => self::NOTE_1,
		];
		self::assertSame(202, $this->deliverCarol($app, $announce)->status);

		$interactions = $this->interactions($published);
		self::assertCount(1, $interactions);
		$event = $interactions[0];
		// The remote object's author stays the status owner; Carol is the
		// reactor named in the payload.
		self::assertSame(self::BOB, $event->actorId);
		self::assertSame(self::NOTE_1, $event->payload['status_id']);
		self::assertSame(self::CAROL, $event->payload['actor_id']);
		self::assertSame('boost', $event->payload['kind']);
		self::assertSame(['alice'], $event->recipientIds);
	}

	/**
	 * @param list<StreamEventDraft> $published
	 *
	 * @return list<StreamEventDraft>
	 */
	private function interactions(array $published): array
	{
		return array_values(array_filter(
			$published,
			static fn (StreamEventDraft $event): bool => $event->name === 'status.interaction',
		));
	}

	public function testObjectsOutsideTheVerifiedAudiencePublishNoLifecycleEvents(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		// Nobody follows Carol, so her addressed reply is stored for the
		// thread but has no home-stream audience at all.
		$app = $this->app(new InMemoryFollowingRepository(), events: $broker);
		$localNoteId = $this->localPost($app, 'public');

		$reply = $this->create(
			'https://remote.example/activities/carol-unseen-reply',
			'https://remote.example/notes/carol-unseen-reply',
			'no audience',
			'2026-11-11T10:01:00Z',
			self::CAROL,
		);
		$reply['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliverCarol($app, $reply)->status);

		$carolDelete = $this->delete(
			'https://remote.example/activities/carol-unseen-delete',
			'https://remote.example/notes/carol-unseen-reply',
		);
		$carolDelete['actor'] = self::CAROL;
		$deleteResponse = $this->deliverCarol($app, $carolDelete);
		self::assertSame(202, $deleteResponse->status, $deleteResponse->body);

		// Alice's own local post legitimately published a create event; Carol's
		// remote objects must not appear in the stream at any point.
		self::assertSame(
			[],
			array_values(array_filter(
				$published,
				static fn (StreamEventDraft $event): bool => $event->actorId === self::CAROL,
			)),
		);
	}

	public function testAnAnnounceWithoutAVerifiedAudiencePublishesNoEvents(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$app = $this->app(events: $broker);

		// No to/cc anywhere and an unknown target: the boost's audience stays
		// unverifiable, so neither its create nor its undo may stream.
		$announce = [
			'id' => 'https://remote.example/activities/announce-unverified',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => 'https://remote.example/notes/unverifiable-target',
		];
		self::assertSame(202, $this->deliver($app, $announce)->status);

		$undo = [
			'id' => 'https://remote.example/activities/undo-unverified',
			'type' => 'Undo',
			'actor' => self::BOB,
			'object' => $announce,
		];
		self::assertSame(202, $this->deliver($app, $undo)->status);

		self::assertSame([], $published);
	}

	public function testStreamRecipientsSkipFollowersWhoHidTheAuthorsDomain(): void
	{
		$published = [];
		$broker = $this->createMock(EventBroker::class);
		$broker->method('publish')->willReturnCallback(
			static function (StreamEventDraft $event) use (&$published): void { $published[] = $event; },
		);
		$hides = new InMemoryHiddenDomainRepository();
		$hides->save(new HiddenDomain('dave', 'remote.example', $this->clock->now()));
		$this->following->insert(new FollowedActor(
			'f-dave',
			'dave',
			self::BOB,
			self::BOB_INBOX,
			Time::parse('2026-11-11T09:30:00Z'),
		));
		$app = $this->app(events: $broker, hiddenDomains: $hides);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-hidden-domain',
			self::NOTE_1,
			'hidden domain post',
			'2026-11-11T10:01:00Z',
		))->status);

		$created = array_values(array_filter(
			$published,
			static fn (StreamEventDraft $event): bool => $event->name === 'status.created',
		));
		self::assertCount(1, $created);
		// Alice still follows Bob; Dave follows him too but hid remote.example.
		self::assertSame(['alice'], $created[0]->recipientIds);
	}

	public function testRemoteBoostNotificationsRespectLocalBlocksAndNotificationMutes(): void
	{
		$blocks = new InMemoryBlockRepository();
		$blocks->insert(new Block('block-bob', 'alice', self::BOB, $this->clock->now()));
		$this->assertRemoteBoostNotificationMissing($this->app(blockRepository: $blocks), 'blocked-local-post');

		$mutes = new InMemoryMuteRepository();
		$mutes->save(new Mute('alice', self::BOB, true, $this->clock->now()));
		$this->assertRemoteBoostNotificationMissing($this->app(muteRepository: $mutes), 'muted-local-post');
	}

	private function assertRemoteBoostNotificationMissing(Application $app, string $content): void
	{
		$local = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => $content, 'visibility' => 'public'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $local->status, $local->body);
		$localNoteId = 'https://localhost:8080/api/v1/posts/' . rawurlencode($local->decodedBody()['post']['id']);
		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-' . $content,
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $localNoteId,
		])->status);

		self::assertSame([], $app->handle(new Request(
			'GET',
			'/api/v1/notifications',
			userId: 'alice',
		))->decodedBody()['notifications']);
	}

	public function testSignedInHomeFeedHidesRemoteRepliesButKeepsRootPosts(): void
	{
		$app = $this->app();
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-root',
			self::NOTE_1,
			'root post',
			'2026-11-11T10:01:00Z',
		))->status);
		$reply = $this->create(
			'https://remote.example/activities/create-reply',
			self::NOTE_2,
			'reply post',
			'2026-11-11T10:02:00Z',
		);
		$reply['object']['inReplyTo'] = ['type' => 'Link', 'href' => self::NOTE_1];
		self::assertSame(202, $this->deliver($app, $reply)->status);

		self::assertSame([self::NOTE_1], array_column($this->feed($app)->decodedBody()['posts'], 'object_id'));
	}

	public function testUndoAnnounceRemovesTheBoostAndIsIdempotent(): void
	{
		$app = $this->app();
		$announce = $this->announce(
			'https://remote.example/activities/announce-undo',
			self::NOTE_3,
			'boosted remote note',
			'2026-11-11T10:03:00Z',
		);

		self::assertSame(202, $this->deliver($app, $announce)->status);
		self::assertCount(1, $this->feed($app)->decodedBody()['posts']);

		$undo = [
			'id' => 'https://remote.example/activities/undo-announce',
			'type' => 'Undo',
			'actor' => self::BOB,
			'object' => $announce,
		];

		self::assertSame(202, $this->deliver($app, $undo)->status);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);

		// A retried Undo after a lost response must not fail when the boost is
		// already gone.
		$retry = array_merge($undo, ['id' => 'https://remote.example/activities/undo-announce-2']);
		self::assertSame(202, $this->deliver($app, $retry)->status);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	public function testUndoAnnounceAcceptsTheAnnounceIdWithoutAnEmbeddedActivity(): void
	{
		$app = $this->app();
		$announce = $this->announce(
			'https://remote.example/activities/announce-id-only',
			self::NOTE_3,
			'boosted remote note',
			'2026-11-11T10:03:00Z',
		);

		self::assertSame(202, $this->deliver($app, $announce)->status);

		$undo = [
			'id' => 'https://remote.example/activities/undo-announce-id-only',
			'type' => 'Undo',
			'actor' => self::BOB,
			'object' => $announce['id'],
		];

		self::assertSame(202, $this->deliver($app, $undo)->status);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	public function testBlockingAnActorHidesItsStoredPostsAndUnblockingRestoresThem(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-blocked',
			self::NOTE_1,
			'blocked later',
			'2026-11-11T10:01:00Z',
		))->status);
		self::assertCount(1, $this->feed($app)->decodedBody()['posts']);

		$blocked = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/blocks',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['actor' => self::BOB], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $blocked->status);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);

		$blockId = $blocked->decodedBody()['block']['id'];
		self::assertSame(
			204,
			$app->handle(new Request('DELETE', '/api/v1/blocks/' . $blockId, userId: 'alice'))->status,
		);
		self::assertSame(
			'blocked later',
			$this->feed($app)->decodedBody()['posts'][0]['content'],
		);
	}

	public function testAnUnfollowedActorChangesNothing(): void
	{
		$app = $this->app(new InMemoryFollowingRepository());

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/unfollowed-create',
			self::NOTE_1,
			'not for us',
			'2026-11-11T10:01:00Z',
		));

		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	public function testABlockedActorChangesNothing(): void
	{
		$bob = self::BOB;
		$app = $this->app($this->following, new class($bob) implements BlockedActorPolicy {
			public function __construct(
				private readonly string $bob,
			) {
			}

			public function isBlocked(string $actorId): bool
			{
				return $actorId === $this->bob;
			}
		});

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/blocked-create',
			self::NOTE_1,
			'blocked',
			'2026-11-11T10:01:00Z',
		));

		self::assertSame(403, $response->status);
		self::assertSame('blocked_actor', $response->decodedBody()['error']['code']);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	public function testAnUpdateReplacesTheStoredVersion(): void
	{
		$app = $this->app();
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first version',
			'2026-11-11T10:01:00Z',
		))->status);

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'edited version',
			'2026-11-11T10:05:00Z',
		))->status);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('edited version', $posts[0]['content']);
	}

	public function testAnUpdateThatNarrowsTheAudienceIsStored(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first version',
			'2026-11-11T10:01:00Z',
		))->status);

		$update = $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'edited version',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['to'] = ['https://remote.example/users/bob/followers'];
		self::assertSame(202, $this->deliver($app, $update)->status);

		$post = $remotePosts->findPostByObjectId(self::NOTE_1);
		self::assertNotNull($post);
		self::assertSame(Visibility::Followers, $post->audience);
		self::assertSame('edited version', $post->content);
	}

	public function testAnUpdateThatWouldWidenTheAudienceIsRefused(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		$create = $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first version',
			'2026-11-11T10:01:00Z',
		);
		$create['to'] = ['https://remote.example/users/bob/followers'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		$update = $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'edited version',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		$response = $this->deliver($app, $update);

		self::assertSame(400, $response->status);
		self::assertSame('unsupported_audience', $response->decodedBody()['error']['code']);

		$post = $remotePosts->findPostByObjectId(self::NOTE_1);
		self::assertNotNull($post);
		self::assertSame(Visibility::Followers, $post->audience);
		self::assertSame('first version', $post->content);
	}

	/**
	 * The first delivery of a reply commits the post (in-memory assembly has
	 * no rollback), then the parent notification insert fails once. The
	 * pending early Update must not be stranded: the peer retry re-delivers
	 * the same signed Create, hits the retransmission branch, and heals
	 * both the notification and the pending update exactly once.
	 */
	public function testAReplyWhoseNotificationFailsIsHealedOnRetry(): void
	{
		$notifications = new FlakyOnceNotificationRepository(new InMemoryNotificationRepository());
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts, notifications: $notifications);
		$localNoteId = $this->localPost($app, 'public');

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-early',
			self::NOTE_2,
			'already edited',
			'2026-11-11T10:05:00Z',
		))->status);

		$create = $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_2,
			'original text',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['inReplyTo'] = $localNoteId;

		$first = $this->deliver($app, $create);
		self::assertSame(500, $first->status, $first->body);

		// The post is stored, but the pending update was not applied yet
		// (the notification step failed before it in the persist closure).
		self::assertSame('original text', $remotePosts->findPostByObjectId(self::NOTE_2)?->content);
		self::assertSame([], $notifications->listFor('alice', 10));

		$retry = $this->deliver($app, $create);
		self::assertSame(202, $retry->status, $retry->body);

		self::assertSame('already edited', $remotePosts->findPostByObjectId(self::NOTE_2)?->content);
		$stored = $notifications->listFor('alice', 10);
		self::assertCount(1, $stored);
		self::assertSame(NotificationType::Mention, $stored[0]->type);
	}

	public function testAnUpdateThatArrivesBeforeItsCreateIsAppliedWhenThePostArrives(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-early',
			self::NOTE_2,
			'already edited',
			'2026-11-11T10:05:00Z',
		))->status);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_2,
			'original text',
			'2026-11-11T10:01:00Z',
		))->status);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('already edited', $posts[0]['content']);
	}

	public function testAnEarlyUpdateThatNarrowsTheAudienceIsAppliedWithThePost(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		$update = $this->update(
			'https://remote.example/activities/update-early',
			self::NOTE_3,
			'followers only now',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['to'] = ['https://remote.example/users/bob/followers'];
		self::assertSame(202, $this->deliver($app, $update)->status);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_3,
			'original text',
			'2026-11-11T10:01:00Z',
		))->status);

		$post = $remotePosts->findPostByObjectId(self::NOTE_3);
		self::assertNotNull($post);
		self::assertSame('followers only now', $post->content);
		self::assertSame(Visibility::Followers, $post->audience);
	}

	public function testAnEarlyUpdateThatWouldWidenTheAudienceKeepsTheCreatedOne(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		$update = $this->update(
			'https://remote.example/activities/update-early',
			self::NOTE_3,
			'edited text',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $update)->status);

		$create = $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_3,
			'original text',
			'2026-11-11T10:01:00Z',
		);
		$create['to'] = ['https://remote.example/users/bob/followers'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		$post = $remotePosts->findPostByObjectId(self::NOTE_3);
		self::assertNotNull($post);
		self::assertSame('edited text', $post->content);
		self::assertSame(Visibility::Followers, $post->audience);
	}

	public function testAnOlderUpdateDoesNotOverwriteANewerOne(): void
	{
		$app = $this->app();
		$this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first version',
			'2026-11-11T10:01:00Z',
		));

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-2',
			self::NOTE_1,
			'newest version',
			'2026-11-11T10:09:00Z',
		))->status);
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'stale version',
			'2026-11-11T10:05:00Z',
		))->status);

		self::assertSame('newest version', $this->feed($app)->decodedBody()['posts'][0]['content']);
	}

	public function testAnUpdateForSomebodyElsesObjectIsRefused(): void
	{
		$app = $this->app();
		$update = $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'not mine',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['attributedTo'] = 'https://mallory.example/users/eve';

		$response = $this->deliver($app, $update);

		self::assertSame(403, $response->status);
		self::assertSame('actor_mismatch', $response->decodedBody()['error']['code']);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	public function testAnUpdateWithoutAnObjectIsRefused(): void
	{
		$response = $this->deliver($this->app(), [
			'id' => 'https://remote.example/activities/update-1',
			'type' => 'Update',
			'actor' => self::BOB,
		]);

		self::assertSame(400, $response->status);
		self::assertSame('invalid_activity', $response->decodedBody()['error']['code']);
	}

	public function testAnUpdateWithEmptyContentIsRefused(): void
	{
		$app = $this->app();
		$this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first version',
			'2026-11-11T10:01:00Z',
		));

		$response = $this->deliver($app, $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'   ',
			'2026-11-11T10:05:00Z',
		));

		self::assertSame(400, $response->status);
		self::assertSame('invalid_activity', $response->decodedBody()['error']['code']);
		self::assertSame('first version', $this->feed($app)->decodedBody()['posts'][0]['content']);
	}

	public function testAnUpdateWithOnlyTypedMetadataIsAccepted(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_1,
			'first version',
			'2026-11-11T10:01:00Z',
		))->status);

		$update = $this->update(
			'https://remote.example/activities/update-1',
			self::NOTE_1,
			'placeholder',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['type'] = 'Article';
		$update['object']['name'] = 'Retitled article';
		unset($update['object']['content']);

		self::assertSame(202, $this->deliver($app, $update)->status);

		$post = $remotePosts->findPostByObjectId(self::NOTE_1);
		self::assertNotNull($post);
		self::assertSame(RemoteObjectType::Article, $post->objectType);
		self::assertSame('Retitled article', $post->metadata?->title);
		self::assertSame('first version', $post->content);
	}

	public function testAnEarlyUpdateWithTypedMetadataIsAppliedWhenThePostArrives(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		$update = $this->update(
			'https://remote.example/activities/update-early',
			self::NOTE_2,
			'placeholder',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['type'] = 'Video';
		$update['object']['name'] = 'Clip title';
		$update['object']['url'] = [
			['type' => 'Link', 'mediaType' => 'video/mp4', 'href' => 'https://remote.example/media/clip.mp4'],
		];
		unset($update['object']['content']);

		self::assertSame(202, $this->deliver($app, $update)->status);
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-1',
			self::NOTE_2,
			'original text',
			'2026-11-11T10:01:00Z',
		))->status);

		$post = $remotePosts->findPostByObjectId(self::NOTE_2);
		self::assertNotNull($post);
		self::assertSame(RemoteObjectType::Video, $post->objectType);
		self::assertSame('original text', $post->content);
		self::assertSame('Clip title', $post->metadata?->title);
		self::assertSame(
			'https://remote.example/media/clip.mp4',
			$post->metadata?->media?->sources['video/mp4'] ?? null,
		);
	}

	public function testAnUnfollowedReplyToAPublicLocalPostIsAcceptedAndNotified(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'public');

		$reply = $this->create(
			'https://remote.example/activities/reply-unfollowed',
			'https://remote.example/notes/reply-unfollowed',
			'hello from afar',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;

		self::assertSame(202, $this->deliver($app, $reply)->status);

		$stored = $remotePosts->findPostByObjectId('https://remote.example/notes/reply-unfollowed');
		self::assertNotNull($stored);
		self::assertSame($localNoteId, $stored->inReplyToId);

		$notifications = $app->handle(new Request(
			'GET',
			'/api/v1/notifications',
			userId: 'alice',
		))->decodedBody()['notifications'];
		self::assertCount(1, $notifications);
		self::assertSame('mention', $notifications[0]['type']);
		self::assertSame('https://remote.example/notes/reply-unfollowed', $notifications[0]['post_id']);

		// The reply is stored for the thread, but nobody follows the actor:
		// it must not appear in the home feed.
		self::assertNotContains(
			'https://remote.example/notes/reply-unfollowed',
			array_column($this->feed($app)->decodedBody()['posts'], 'object_id'),
		);
	}

	public function testAnUnfollowedReplyToAnUnlistedLocalPostIsAccepted(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'unlisted');

		$reply = $this->create(
			'https://remote.example/activities/reply-unlisted',
			'https://remote.example/notes/reply-unlisted',
			'reply to unlisted',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;

		self::assertSame(202, $this->deliver($app, $reply)->status);
		self::assertNotNull($remotePosts->findPostByObjectId('https://remote.example/notes/reply-unlisted'));
	}

	public function testAnUnfollowedReplyToAFollowersOnlyPostWaitsForTheFollow(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'followers');

		$reply = $this->create(
			'https://remote.example/activities/reply-private-1',
			'https://remote.example/notes/reply-private-1',
			'too early',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;

		$response = $this->deliver($app, $reply);
		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
		self::assertNull($remotePosts->findPostByObjectId('https://remote.example/notes/reply-private-1'));

		// Once the actor follows the author, the same reply is addressed and
		// entitled: it is accepted and notifies the author.
		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/follow-alice',
			'type' => 'Follow',
			'actor' => self::BOB,
			'object' => 'https://localhost:8080/@alice',
		])->status);

		$reply['id'] = 'https://remote.example/activities/reply-private-2';
		$reply['object']['id'] = 'https://remote.example/notes/reply-private-2';
		self::assertSame(202, $this->deliver($app, $reply)->status);
		self::assertNotNull($remotePosts->findPostByObjectId('https://remote.example/notes/reply-private-2'));

		$notifications = $app->handle(new Request(
			'GET',
			'/api/v1/notifications',
			userId: 'alice',
		))->decodedBody()['notifications'];
		self::assertCount(2, $notifications);
	}

	public function testAnUnfollowedReplyToADeletedLocalPostIsRefused(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		[$postId, $localNoteId] = $this->localPostWithId($app, 'public');

		$deleted = $app->handle(new Request('DELETE', '/api/v1/posts/' . $postId, userId: 'alice'));
		self::assertSame(204, $deleted->status, $deleted->body);

		$reply = $this->create(
			'https://remote.example/activities/reply-deleted',
			'https://remote.example/notes/reply-deleted',
			'too late',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;

		$response = $this->deliver($app, $reply);
		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
	}

	public function testAnUnfollowedReplyToAnUnknownParentIsRefused(): void
	{
		$app = $this->app(new InMemoryFollowingRepository());

		$reply = $this->create(
			'https://remote.example/activities/reply-unknown',
			'https://remote.example/notes/reply-unknown',
			'nowhere',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = 'https://elsewhere.example/notes/unknown';

		$response = $this->deliver($app, $reply);
		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
	}

	public function testAnUnfollowedReplyToAnUncachedPublicParentIsAcceptedThroughTheImporter(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(
			new InMemoryFollowingRepository(),
			remotePosts: $remotePosts,
			remotePostImporter: $this->importer($remotePosts, Visibility::Public),
		);

		$reply = $this->create(
			'https://remote.example/activities/reply-imported-parent',
			'https://remote.example/notes/reply-imported-parent',
			'nested reply',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = 'https://elsewhere.example/notes/parent';

		$response = $this->deliver($app, $reply);
		self::assertSame(202, $response->status, $response->body);

		$stored = $remotePosts->findPostByObjectId('https://remote.example/notes/reply-imported-parent');
		self::assertNotNull($stored);
		self::assertSame('https://elsewhere.example/notes/parent', $stored->inReplyToId);
	}

	public function testAnUnfollowedReplyToAnUncachedParentStaysRefusedWithoutAPublicAudience(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(
			new InMemoryFollowingRepository(),
			remotePosts: $remotePosts,
			remotePostImporter: $this->importer($remotePosts, Visibility::Followers),
		);

		$reply = $this->create(
			'https://remote.example/activities/reply-private-parent',
			'https://remote.example/notes/reply-private-parent',
			'should not land',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = 'https://elsewhere.example/notes/private-parent';

		$response = $this->deliver($app, $reply);
		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
		self::assertNull($remotePosts->findPostByObjectId('https://remote.example/notes/reply-private-parent'));
	}

	public function testABoostOfABoostIsStoredAgainstTheCanonicalObject(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		$create = $this->create(
			'https://remote.example/activities/create-boosted',
			self::NOTE_1,
			'amplified twice',
			'2026-11-11T10:01:00Z',
		);
		$create['object']['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $create)->status);

		$first = $this->announce(
			'https://remote.example/activities/announce-first',
			self::NOTE_1,
			'amplified twice',
			'2026-11-11T10:02:00Z',
		);
		$first['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		self::assertSame(202, $this->deliver($app, $first)->status);

		// carol boosts bob's Announce itself: the announced id is the first
		// boost's activity id, and the stored row must land on the root post.
		$second = [
			'id' => 'https://remote.example/activities/announce-second',
			'type' => 'Announce',
			'actor' => self::CAROL,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => 'https://remote.example/activities/announce-first',
			'published' => '2026-11-11T10:03:00Z',
		];
		self::assertSame(202, $this->deliverCarol($app, $second)->status);

		$stored = $remotePosts->findByActivityId('https://remote.example/activities/announce-second');
		self::assertNotNull($stored);
		self::assertSame(self::NOTE_1, $stored->objectId);
		self::assertSame(2, $remotePosts->boostCountsForObjects([self::NOTE_1])[self::NOTE_1]);
	}

	public function testAnUnfollowedBoostOfAnUncachedPublicRemotePostIsAcceptedThroughTheImporter(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(
			new InMemoryFollowingRepository(),
			remotePosts: $remotePosts,
			remotePostImporter: $this->importer($remotePosts, Visibility::Public),
		);

		$response = $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-imported',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => 'https://elsewhere.example/notes/boost-target',
		]);

		self::assertSame(202, $response->status, $response->body);
		self::assertNotNull(
			$remotePosts->findByActivityId('https://remote.example/activities/boost-imported'),
		);
	}

	public function testACreateForAnImportedPlaceholderReplacesItWithTheDeliveredActivity(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$importer = $this->importer($remotePosts, Visibility::Public, self::BOB);
		$importer->ensure('https://remote.example/notes/delivered-later');

		$app = $this->app(remotePosts: $remotePosts, remotePostImporter: $importer);

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/create-delivered-later',
			'https://remote.example/notes/delivered-later',
			'the real delivery',
			'2026-11-11T10:01:00Z',
		));
		self::assertSame(202, $response->status, $response->body);

		$stored = $remotePosts->findPostByObjectId('https://remote.example/notes/delivered-later');
		self::assertNotNull($stored);
		self::assertSame('https://remote.example/activities/create-delivered-later', $stored->activityId);
		self::assertSame('the real delivery', $stored->content);
	}

	public function testACreateSharingThePlaceholderActivityIdReplacesItInPlace(): void
	{
		// Mastodon addresses the Create and its object with one URI, so the
		// delivered activity id is the placeholder's primary key.
		$remotePosts = new InMemoryRemotePostRepository();
		$importer = $this->importer($remotePosts, Visibility::Public, self::BOB);
		$importer->ensure('https://remote.example/notes/same-id');

		$app = $this->app(remotePosts: $remotePosts, remotePostImporter: $importer);

		$response = $this->deliver($app, $this->create(
			'https://remote.example/notes/same-id',
			'https://remote.example/notes/same-id',
			'the real delivery',
			'2026-11-11T10:01:00Z',
		));
		self::assertSame(202, $response->status, $response->body);

		$stored = $remotePosts->findPostByObjectId('https://remote.example/notes/same-id');
		self::assertNotNull($stored);
		self::assertSame('https://remote.example/notes/same-id', $stored->activityId);
		self::assertSame('the real delivery', $stored->content);
		self::assertNull($stored->deletedAt);
	}

	public function testACreateRevivesAPlaceholderRetiredByAnEarlierDelivery(): void
	{
		// The pre-fix inbox tombstoned the placeholder and then conflicted
		// with its own row, leaving a deleted row that rejected every retry.
		$remotePosts = new InMemoryRemotePostRepository();
		$importer = $this->importer($remotePosts, Visibility::Public, self::BOB);
		$importer->ensure('https://remote.example/notes/retired');
		$remotePosts->softDeletePostByObjectId(
			'https://remote.example/notes/retired',
			self::BOB,
			new \DateTimeImmutable('2026-11-11T10:00:00Z'),
		);

		$app = $this->app(remotePosts: $remotePosts, remotePostImporter: $importer);

		$response = $this->deliver($app, $this->create(
			'https://remote.example/notes/retired',
			'https://remote.example/notes/retired',
			'the real delivery',
			'2026-11-11T10:01:00Z',
		));
		self::assertSame(202, $response->status, $response->body);

		$stored = $remotePosts->findPostByObjectId('https://remote.example/notes/retired');
		self::assertNotNull($stored);
		self::assertSame('the real delivery', $stored->content);
		self::assertNull($stored->deletedAt);
	}

	public function testAFollowedBoostOfAnUncachedObjectIsReconciledThroughTheImporter(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(
			remotePosts: $remotePosts,
			remotePostImporter: $this->importer($remotePosts, Visibility::Public),
		);

		// Bob is followed, so no addressed-boost gate runs; the Announce still
		// names an object the store does not know. The importer fetches the
		// canonical object and the boost snapshot carries its verified
		// content and author rather than the embedded claims.
		$response = $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-uncached',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => [
				'id' => 'https://elsewhere.example/notes/uncached',
				'type' => 'Note',
				'content' => 'unverified embedded copy',
				'attributedTo' => self::BOB,
			],
		]);

		self::assertSame(202, $response->status, $response->body);
		$boost = $remotePosts->findByActivityId('https://remote.example/activities/boost-uncached');
		self::assertNotNull($boost);
		self::assertSame('imported remote post', $boost->content);
		self::assertSame(self::CAROL, $boost->objectAuthorId);
	}

	public function testAFollowedBoostOfALocalPostNeverTouchesTheImporter(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$calls = 0;
		$importer = new class ($calls) implements RemotePostImporter {
			public function __construct(public int $calls)
			{
			}

			public function ensure(string $objectId): ?RemotePost
			{
				$this->calls++;

				return null;
			}
		};
		$app = $this->app(remotePosts: $remotePosts, remotePostImporter: $importer);
		$localNoteId = $this->localPost($app, 'public');

		$response = $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-local',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $localNoteId,
		]);

		self::assertSame(202, $response->status, $response->body);
		self::assertNotNull($remotePosts->findByActivityId('https://remote.example/activities/boost-local'));
		// A local object id is resolved locally; fetching it over HTTP would
		// be both wrong and a self-request.
		self::assertSame(0, $importer->calls);
	}

	public function testASecondCreateForTheSameObjectIsAnIdempotentNoOp(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-once',
			'https://remote.example/notes/once',
			'only once',
			'2026-11-11T10:01:00Z',
		))->status);
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-twice',
			'https://remote.example/notes/once',
			'only once',
			'2026-11-11T10:01:00Z',
		))->status);

		self::assertNull($remotePosts->findByActivityId('https://remote.example/activities/create-twice'));
		self::assertSame(
			'https://remote.example/activities/create-once',
			$remotePosts->findPostByObjectId('https://remote.example/notes/once')?->activityId,
		);
	}

	public function testAnUnfollowedReplyToABlockedAuthorsPostIsRefused(): void
	{
		$blocks = new InMemoryBlockRepository();
		$blocks->insert(new Block('block-bob-for-reply', 'alice', self::BOB, $this->clock->now()));
		$app = $this->app(new InMemoryFollowingRepository(), blockRepository: $blocks);
		$localNoteId = $this->localPost($app, 'public');

		$reply = $this->create(
			'https://remote.example/activities/reply-blocked-author',
			'https://remote.example/notes/reply-blocked-author',
			'blocked',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;

		$response = $this->deliver($app, $reply);
		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
	}

	public function testAnUnfollowedBoostOfAPublicLocalPostIsAccepted(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'public');

		$response = $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-unfollowed',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $localNoteId,
		]);

		self::assertSame(202, $response->status);
		self::assertNotNull($remotePosts->findByActivityId('https://remote.example/activities/boost-unfollowed'));

		$notifications = $app->handle(new Request(
			'GET',
			'/api/v1/notifications',
			userId: 'alice',
		))->decodedBody()['notifications'];
		self::assertCount(1, $notifications);
		self::assertSame('reblog', $notifications[0]['type']);
	}

	public function testAnUnfollowedBoostOfAFollowersOnlyLocalPostIsRefused(): void
	{
		$app = $this->app(new InMemoryFollowingRepository());
		$localNoteId = $this->localPost($app, 'followers');

		$response = $this->deliver($app, [
			'id' => 'https://remote.example/activities/boost-private',
			'type' => 'Announce',
			'actor' => self::BOB,
			'object' => $localNoteId,
		]);

		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
	}

	public function testAnUnfollowedActorUpdatesAndDeletesItsAddressedReply(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'public');

		$reply = $this->create(
			'https://remote.example/activities/reply-lifecycle',
			'https://remote.example/notes/reply-lifecycle',
			'original reply',
			'2026-11-11T10:01:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliver($app, $reply)->status);

		$update = $this->update(
			'https://remote.example/activities/update-lifecycle',
			'https://remote.example/notes/reply-lifecycle',
			'edited reply',
			'2026-11-11T10:05:00Z',
		);
		self::assertSame(202, $this->deliver($app, $update)->status);
		self::assertSame(
			'edited reply',
			$remotePosts->findPostByObjectId('https://remote.example/notes/reply-lifecycle')?->content,
		);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-lifecycle',
			'https://remote.example/notes/reply-lifecycle',
		))->status);
		self::assertNotNull(
			$remotePosts->findByActivityId('https://remote.example/activities/reply-lifecycle')?->deletedAt,
		);
	}

	public function testAnUnfollowedActorCannotChangeAnotherActorsStoredPost(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(new InMemoryFollowingRepository(), remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'public');

		// Carol's addressed reply is stored even though nobody follows her.
		$carolReply = $this->create(
			'https://remote.example/activities/carol-reply',
			'https://remote.example/notes/carol-reply',
			'carol says hi',
			'2026-11-11T10:01:00Z',
			self::CAROL,
		);
		$carolReply['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliverCarol($app, $carolReply)->status);

		// Bob is not followed either, and the post is not his: refused.
		$foreignUpdate = $this->update(
			'https://remote.example/activities/bob-edit-carol',
			'https://remote.example/notes/carol-reply',
			'vandalised',
			'2026-11-11T10:06:00Z',
		);
		$response = $this->deliver($app, $foreignUpdate);
		self::assertSame(403, $response->status);
		self::assertSame('not_followed', $response->decodedBody()['error']['code']);
		self::assertSame(
			'carol says hi',
			$remotePosts->findPostByObjectId('https://remote.example/notes/carol-reply')?->content,
		);

		// Carol herself may still edit her own reply.
		$ownUpdate = $this->update(
			'https://remote.example/activities/carol-edit',
			'https://remote.example/notes/carol-reply',
			'carol edits',
			'2026-11-11T10:07:00Z',
		);
		$ownUpdate['actor'] = self::CAROL;
		$ownUpdate['object']['attributedTo'] = self::CAROL;
		self::assertSame(202, $this->deliverCarol($app, $ownUpdate)->status);
		self::assertSame(
			'carol edits',
			$remotePosts->findPostByObjectId('https://remote.example/notes/carol-reply')?->content,
		);
	}

	public function testADeleteBeforeItsCreateBlocksTheLateDelivery(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		// The Delete names an object this instance never stored.
		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-early',
			'https://remote.example/notes/deleted-early',
		))->status);

		// The delayed Create is accepted but stores nothing.
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-late',
			'https://remote.example/notes/deleted-early',
			'returned from the dead',
			'2026-11-11T10:01:00Z',
		))->status);

		self::assertNull($remotePosts->findPostByObjectId('https://remote.example/notes/deleted-early'));
		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
	}

	public function testADeleteNamingTheCreateActivityIdBlocksTheCreate(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		// Some peers delete by activity id rather than object id.
		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/delete-by-activity',
			'type' => 'Delete',
			'actor' => self::BOB,
			'object' => 'https://remote.example/activities/create-by-activity',
		])->status);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-by-activity',
			'https://remote.example/notes/deleted-by-activity',
			'returned from the dead',
			'2026-11-11T10:01:00Z',
		))->status);

		self::assertNull($remotePosts->findPostByObjectId('https://remote.example/notes/deleted-by-activity'));
	}

	public function testADeleteAfterCreateBlocksARedeliveryWithAFreshActivityId(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-then-delete',
			'https://remote.example/notes/then-deleted',
			'gone soon',
			'2026-11-11T10:01:00Z',
		))->status);
		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-known',
			'https://remote.example/notes/then-deleted',
		))->status);

		// A peer that never saw the Delete retries the Create under a new
		// activity id; the tombstone still applies.
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-again',
			'https://remote.example/notes/then-deleted',
			'gone soon',
			'2026-11-11T10:01:00Z',
		))->status);

		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
		self::assertNull($remotePosts->findPostByObjectId('https://remote.example/notes/then-deleted'));
	}

	public function testAnUpdateForADeleteBeforeCreateObjectIsNotHeldForLater(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);

		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/delete-then-update',
			'https://remote.example/notes/update-after-delete',
		))->status);
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-tombstoned',
			'https://remote.example/notes/update-after-delete',
			'edited after delete',
			'2026-11-11T10:05:00Z',
		))->status);
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-after-update',
			'https://remote.example/notes/update-after-delete',
			'original text',
			'2026-11-11T10:01:00Z',
		))->status);

		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
		self::assertNull($remotePosts->findPostByObjectId('https://remote.example/notes/update-after-delete'));
	}

	public function testADeleteCannotSuppressAnotherActorsObject(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$app = $this->app(remotePosts: $remotePosts);
		$localNoteId = $this->localPost($app, 'public');

		// Bob deletes an object id he does not own; only his own scope is
		// tombstoned.
		self::assertSame(202, $this->deliver($app, $this->delete(
			'https://remote.example/activities/bob-deletes-carols',
			'https://remote.example/notes/carols-note',
		))->status);

		$carolCreate = $this->create(
			'https://remote.example/activities/carol-create',
			'https://remote.example/notes/carols-note',
			'carol original',
			'2026-11-11T10:01:00Z',
			self::CAROL,
		);
		$carolCreate['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliverCarol($app, $carolCreate)->status);

		self::assertNotNull($remotePosts->findPostByObjectId('https://remote.example/notes/carols-note'));
	}

	public function testARemoteReplyToAPostThatAllowsNobodyIsRefused(): void
	{
		$app = $this->app();
		$localNoteId = $this->localPost($app, 'public', 'nobody');

		$reply = $this->create(
			'https://remote.example/activities/reply-nobody',
			'https://remote.example/notes/reply-nobody',
			'hi',
			'2026-11-11T10:05:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;

		$response = $this->deliver($app, $reply);

		self::assertSame(403, $response->status);
		self::assertSame('reply_not_allowed', $response->decodedBody()['error']['code']);
	}

	public function testARemoteReplyToAFollowersGatedPostFollowsTheGraph(): void
	{
		$app = $this->app();
		$localNoteId = $this->localPost($app, 'public', 'followers');

		// bob follows alice, so the followers part admits him; carol does not.
		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/follow-for-replies',
			'type' => 'Follow',
			'actor' => self::BOB,
			'object' => 'https://localhost:8080/@alice',
		])->status);

		$reply = $this->create(
			'https://remote.example/activities/reply-follower',
			'https://remote.example/notes/reply-follower',
			'follower says hi',
			'2026-11-11T10:05:00Z',
		);
		$reply['object']['inReplyTo'] = $localNoteId;
		self::assertSame(202, $this->deliver($app, $reply)->status);

		$carolReply = $this->create(
			'https://remote.example/activities/carol-reply-gated',
			'https://remote.example/notes/carol-reply-gated',
			'carol says hi',
			'2026-11-11T10:06:00Z',
			self::CAROL,
		);
		$carolReply['object']['inReplyTo'] = $localNoteId;
		$response = $this->deliverCarol($app, $carolReply);

		self::assertSame(403, $response->status);
		self::assertSame('reply_not_allowed', $response->decodedBody()['error']['code']);
	}

	private function app(
		?InMemoryFollowingRepository $following = null,
		?BlockedActorPolicy $blockedActors = null,
		?EventBroker $events = null,
		?InMemoryBlockRepository $blockRepository = null,
		?InMemoryMuteRepository $muteRepository = null,
		?InMemoryHiddenDomainRepository $hiddenDomains = null,
		?InMemoryRemotePostRepository $remotePosts = null,
		?RemotePostImporter $remotePostImporter = null,
	?NotificationRepository $notifications = null,
	): Application {
		return Application::inMemory(
			clock: $this->clock,
			httpClient: $this->http,
			signingKey: self::$localKey,
			actorResolver: new InMemoryActorResolver([
				self::BOB_KEY => new RemoteActor(
					self::BOB,
					self::BOB_KEY,
					self::BOB_INBOX,
					self::$remoteKey->publicKeyPem(),
				),
				self::CAROL_KEY => new RemoteActor(
					self::CAROL,
					self::CAROL_KEY,
					self::CAROL_INBOX,
					self::$carolKey->publicKeyPem(),
				),
			]),
			activityLog: new InMemoryActivityLog(),
			followingRepository: $following ?? $this->following,
			blockedActors: $blockedActors,
			blockRepository: $blockRepository,
			muteRepository: $muteRepository,
			hiddenDomainRepository: $hiddenDomains,
			eventBroker: $events,
			remotePostRepository: $remotePosts,
			remotePostImporter: $remotePostImporter,
			notificationRepository: $notifications,
		);
	}

	private function feed(Application $app): Response
	{
		return $app->handle(new Request('GET', '/api/v1/timelines/home', userId: 'alice'));
	}

	private function feedWithReplies(Application $app): Response
	{
		return $app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			['hide_replies' => 'false'],
			userId: 'alice',
		));
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliver(Application $app, array $activity): Response
	{
		return $this->deliverAs($app, $activity, self::$remoteKey, self::BOB_KEY);
	}

	private function deliverCarol(Application $app, array $activity): Response
	{
		return $this->deliverAs($app, $activity, self::$carolKey, self::CAROL_KEY);
	}

	private function deliverAs(Application $app, array $activity, RsaKeyPair $key, string $keyId): Response
	{
		$body = json_encode($activity, JSON_THROW_ON_ERROR);
		$headers = HttpSignature::sign(
			$key,
			$keyId,
			'POST',
			'/inbox',
			'localhost',
			$body,
			$this->clock->now(),
		);

		return $app->handle(new Request(
			method: 'POST',
			path: '/inbox',
			headers: $headers,
			body: $body,
		));
	}

	/**
	 * Creates a local post for alice and returns its ActivityPub note id.
	 */
	private function localPost(Application $app, string $visibility, ?string $replyPolicy = null): string
	{
		return $this->localPostWithId($app, $visibility, $replyPolicy)[1];
	}

	/**
	 * @return array{0: string, 1: string} the post id and its note id
	 */
	private function localPostWithId(Application $app, string $visibility, ?string $replyPolicy = null): array
	{
		$body = ['content' => 'local ' . $visibility . ' post', 'visibility' => $visibility];
		if ($replyPolicy !== null) {
			$body['reply_policy'] = $replyPolicy;
		}

		$local = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $local->status, $local->body);
		$postId = $local->decodedBody()['post']['id'];

		return [$postId, 'https://localhost:8080/api/v1/posts/' . rawurlencode($postId)];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function create(
		string $activityId,
		string $noteId,
		string $content,
		string $publishedAt,
		string $actor = self::BOB,
	): array {
		return [
			'id' => $activityId,
			'type' => 'Create',
			'actor' => $actor,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'published' => $publishedAt,
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => $actor,
				'content' => $content,
				'published' => $publishedAt,
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function announce(string $activityId, string $noteId, string $content, string $publishedAt): array
	{
		return [
			'id' => $activityId,
			'type' => 'Announce',
			'actor' => self::BOB,
			'published' => $publishedAt,
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => self::BOB,
				'content' => $content,
				'published' => $publishedAt,
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function update(string $activityId, string $noteId, string $content, string $updatedAt): array
	{
		return [
			'id' => $activityId,
			'type' => 'Update',
			'actor' => self::BOB,
			'published' => $updatedAt,
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => self::BOB,
				'content' => $content,
				'published' => '2026-11-11T10:01:00Z',
				'updated' => $updatedAt,
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function delete(string $activityId, string $noteId): array
	{
		return [
			'id' => $activityId,
			'type' => 'Delete',
			'actor' => self::BOB,
			'object' => [
				'id' => $noteId,
				'type' => 'Tombstone',
			],
		];
	}

	private function importer(
		InMemoryRemotePostRepository $posts,
		Visibility $audience,
		string $author = self::CAROL,
	): RemotePostImporter {
		return new class ($posts, $audience, $author) implements RemotePostImporter {
			public function __construct(
				private readonly InMemoryRemotePostRepository $posts,
				private readonly Visibility $audience,
				private readonly string $author,
			) {
			}

			public function ensure(string $objectId): ?RemotePost
			{
				$post = new RemotePost(
					activityId: $objectId,
					objectId: $objectId,
					actorId: $this->author,
					kind: RemotePostKind::Post,
					content: 'imported remote post',
					contentWarning: null,
					publishedAt: new \DateTimeImmutable('2026-11-11T09:00:00Z'),
					objectAuthorId: $this->author,
					audience: $this->audience,
				);
				$this->posts->insert($post);

				return $post;
			}
		};
	}

	private function follow(string $localUserId, string $actorId): void
	{
		$this->following->insert(new FollowedActor(
			'f1',
			$localUserId,
			$actorId,
			self::BOB_INBOX,
			Time::parse('2026-11-11T09:00:00Z'),
		));
	}
}

final class FlakyOnceNotificationRepository implements NotificationRepository
{
	public function __construct(
		private readonly InMemoryNotificationRepository $inner,
		private int $failuresLeft = 1,
	) {
	}

	public function insert(\AlohaSocial\Core\Domain\Notification\Notification $notification): void
	{
		if ($this->failuresLeft > 0) {
			--$this->failuresLeft;
			// A plain RuntimeException, not DatabaseException: the service
			// deliberately swallows storage exceptions (the primary write
			// must survive), so only a non-storage failure propagates —
			// which is exactly the failure the heal path exists for.
			throw new \RuntimeException('injected notification failure');
		}

		$this->inner->insert($notification);
	}

	public function find(string $id): ?\AlohaSocial\Core\Domain\Notification\Notification
	{
		return $this->inner->find($id);
	}

	public function listFor(
		string $recipientId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
		array $types = [],
		array $excludeTypes = [],
		bool $includeRead = false,
		array $excludeActorIds = [],
		?string $accountId = null,
	): array {
		return $this->inner->listFor($recipientId, $limit, $before, $beforeId, $after, $afterId, $types, $excludeTypes, $includeRead, $excludeActorIds, $accountId);
	}

	public function markRead(string $id, string $recipientId, DateTimeImmutable $readAt): bool
	{
		return $this->inner->markRead($id, $recipientId, $readAt);
	}

	public function markAllRead(string $recipientId, DateTimeImmutable $readAt): int
	{
		return $this->inner->markAllRead($recipientId, $readAt);
	}

	public function countReadBefore(DateTimeImmutable $before): int
	{
		return $this->inner->countReadBefore($before);
	}

	public function deleteReadBefore(DateTimeImmutable $before, int $limit): int
	{
		return $this->inner->deleteReadBefore($before, $limit);
	}

	public function countUnread(
		string $recipientId,
		?string $accountId = null,
		array $types = [],
		array $excludeTypes = [],
		array $excludeActorIds = [],
	): int {
		return $this->inner->countUnread($recipientId, $accountId, $types, $excludeTypes, $excludeActorIds);
	}

	public function markStatusForActor(
		string $recipientId,
		string $actorId,
		NotificationRecordStatus $from,
		NotificationRecordStatus $to,
	): int {
		return $this->inner->markStatusForActor($recipientId, $actorId, $from, $to);
	}
}
