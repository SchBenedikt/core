<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Service\Federation\RemoteStatusEventFactory;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RemoteStatusEventFactoryTest extends TestCase
{
	private const ACTOR = 'https://peer.example/users/bob';

	private RemoteStatusEventFactory $factory;

	protected function setUp(): void
	{
		$this->factory = new RemoteStatusEventFactory();
	}

	public function testPublicRemotePostProducesAHomeOnlyRecipientEvent(): void
	{
		$event = $this->factory->forCreate(
			$this->post(),
			['object' => ['to' => ['https://www.w3.org/ns/activitystreams#Public']]],
			['alice', 'alice', 'carol'],
		);

		self::assertNotNull($event);
		self::assertSame('status.created', $event->name);
		self::assertSame(StreamAudience::Followers, $event->audience);
		self::assertSame(self::ACTOR, $event->actorId);
		self::assertSame(['alice', 'carol'], $event->recipientIds);
		self::assertSame(['status_id' => 'https://peer.example/posts/1'], $event->payload);
	}

	public function testUnlistedRemotePostIsNotExposedOnPublicStream(): void
	{
		$event = $this->factory->forCreate(
			$this->post(),
			['object' => ['to' => [self::ACTOR . '/followers'], 'cc' => 'https://www.w3.org/ns/activitystreams#Public']],
			['alice'],
		);

		self::assertNotNull($event);
		self::assertSame(StreamAudience::Followers, $event->audience);
	}

	public function testUpdateUsesTheRemoteObjectIdAndItsEditTimestamp(): void
	{
		$remotePost = $this->post();
		$remotePost = new RemotePost(
			activityId: $remotePost->activityId,
			objectId: $remotePost->objectId,
			actorId: $remotePost->actorId,
			kind: $remotePost->kind,
			content: 'An edited remote status',
			contentWarning: null,
			publishedAt: $remotePost->publishedAt,
			objectAuthorId: $remotePost->objectAuthorId,
			updatedAt: new DateTimeImmutable('2026-11-25T00:01:00Z'),
		);
		$event = $this->factory->forUpdate(
			$remotePost,
			['object' => ['to' => ['https://www.w3.org/ns/activitystreams#Public']]],
			['alice'],
		);

		self::assertNotNull($event);
		self::assertSame('status.updated', $event->name);
		self::assertSame(['status_id' => 'https://peer.example/posts/1'], $event->payload);
		self::assertSame('2026-11-25T00:01:00Z', $event->occurredAt);
	}

	public function testFollowersOnlyRemotePostsAreScopedAndDirectPostsProduceNoEvent(): void
	{
		$activity = ['object' => ['to' => [self::ACTOR . '/followers']]];
		$followersOnly = $this->factory->forCreate($this->post(), $activity, ['alice']);

		self::assertNotNull($followersOnly);
		self::assertSame(StreamAudience::Followers, $followersOnly->audience);

		self::assertNull($this->factory->forCreate(
			$this->post(),
			['object' => ['to' => ['https://server.example/users/alice']]],
			['alice'],
		));
	}

	public function testTheVerifiedAudienceWinsOverRawAddresses(): void
	{
		// A direct post whose addresses happen to name the followers
		// collection must stay silent: ingest already classified it.
		self::assertNull($this->factory->forCreate(
			$this->post(audience: Visibility::Direct),
			['object' => ['to' => [self::ACTOR . '/followers']]],
			['alice'],
		));

		// A followers-only post addressed through a nonstandard collection
		// URL still produces an event: the stored audience is authoritative.
		$event = $this->factory->forCreate(
			$this->post(audience: Visibility::Followers),
			['object' => ['to' => ['https://peer.example/people/bob/followers']]],
			['alice'],
		);

		self::assertNotNull($event);
		self::assertSame('status.created', $event->name);
	}

	public function testLegacyRowsFallBackToTheAdvertisedFollowersUrl(): void
	{
		$activity = ['object' => ['to' => ['https://peer.example/people/bob/followers']]];

		// Without the verified URL the nonstandard collection cannot be
		// recognised and the event is dropped.
		self::assertNull($this->factory->forCreate($this->post(), $activity, ['alice']));

		$event = $this->factory->forCreate(
			$this->post(),
			$activity,
			['alice'],
			'https://peer.example/people/bob/followers',
		);

		self::assertNotNull($event);
		self::assertSame(StreamAudience::Followers, $event->audience);
	}

	public function testBoostsAndEventsWithoutLocalFollowersAreNotPublished(): void
	{
		self::assertNull($this->factory->forCreate(
			$this->post(RemotePostKind::Boost),
			['object' => ['to' => ['https://www.w3.org/ns/activitystreams#Public']]],
			['alice'],
		));
		self::assertNull($this->factory->forCreate(
			$this->post(),
			['object' => ['to' => ['https://www.w3.org/ns/activitystreams#Public']]],
			[],
		));
	}

	public function testAnnounceProducesACreateEventKeyedByTheActivityId(): void
	{
		$event = $this->factory->forAnnounce($this->post(RemotePostKind::Boost, Visibility::Public), ['alice']);

		self::assertNotNull($event);
		self::assertSame('status.created', $event->name);
		self::assertSame(StreamAudience::Followers, $event->audience);
		self::assertSame(self::ACTOR, $event->actorId);
		self::assertSame(['alice'], $event->recipientIds);
		self::assertSame(
			['status_id' => 'https://peer.example/activities/1', 'object_id' => 'https://peer.example/posts/1'],
			$event->payload,
		);
		self::assertSame('2026-11-25T00:00:00Z', $event->occurredAt);
	}

	public function testAnnounceWithoutAVerifiedAudienceOrFollowersStaysSilent(): void
	{
		self::assertNull($this->factory->forAnnounce($this->post(RemotePostKind::Boost), ['alice']));
		self::assertNull($this->factory->forAnnounce(
			$this->post(RemotePostKind::Boost, Visibility::Direct),
			['alice'],
		));
		self::assertNull($this->factory->forAnnounce(
			$this->post(RemotePostKind::Boost, Visibility::Public),
			[],
		));
		// A plain post is not a boost event.
		self::assertNull($this->factory->forAnnounce($this->post(RemotePostKind::Post, Visibility::Public), ['alice']));
	}

	public function testDeleteUsesTheSameCanonicalIdAsTheMatchingCreate(): void
	{
		$post = $this->post(audience: Visibility::Public);
		$event = $this->factory->forDelete($post, ['alice'], '2026-11-26T00:00:00Z');

		self::assertNotNull($event);
		self::assertSame('status.deleted', $event->name);
		self::assertSame(['status_id' => 'https://peer.example/posts/1'], $event->payload);
		self::assertSame('2026-11-26T00:00:00Z', $event->occurredAt);
		self::assertSame(['alice'], $event->recipientIds);
	}

	public function testDeleteOfABoostIsKeyedByTheAnnounceActivityId(): void
	{
		$event = $this->factory->forDelete(
			$this->post(RemotePostKind::Boost, Visibility::Followers),
			['alice'],
			'2026-11-26T00:00:00Z',
		);

		self::assertNotNull($event);
		self::assertSame('status.deleted', $event->name);
		self::assertSame(
			['status_id' => 'https://peer.example/activities/1', 'object_id' => 'https://peer.example/posts/1'],
			$event->payload,
		);
	}

	public function testDeleteFailsClosedForUnverifiedRestrictedOrAudienceLessRows(): void
	{
		// Legacy rows never verified an audience: nothing may be retracted.
		self::assertNull($this->factory->forDelete($this->post(), ['alice'], '2026-11-26T00:00:00Z'));
		self::assertNull($this->factory->forDelete(
			$this->post(audience: Visibility::Direct),
			['alice'],
			'2026-11-26T00:00:00Z',
		));
		// A boost whose audience stayed unknown at ingest emitted no create.
		self::assertNull($this->factory->forDelete(
			$this->post(RemotePostKind::Boost),
			['alice'],
			'2026-11-26T00:00:00Z',
		));
		self::assertNull($this->factory->forDelete(
			$this->post(audience: Visibility::Public),
			[],
			'2026-11-26T00:00:00Z',
		));
	}

	private function post(RemotePostKind $kind = RemotePostKind::Post, ?Visibility $audience = null): RemotePost
	{
		return new RemotePost(
			activityId: 'https://peer.example/activities/1',
			objectId: 'https://peer.example/posts/1',
			actorId: self::ACTOR,
			kind: $kind,
			content: 'A remote status',
			contentWarning: null,
			publishedAt: new DateTimeImmutable('2026-11-25T00:00:00Z'),
			objectAuthorId: self::ACTOR,
			audience: $audience,
		);
	}
}
