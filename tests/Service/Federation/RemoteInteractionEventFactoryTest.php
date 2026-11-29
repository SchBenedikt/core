<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Service\Federation\RemoteInteractionEventFactory;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class RemoteInteractionEventFactoryTest extends TestCase
{
	private const REACTOR = 'https://peer.example/users/carol';

	private const TARGET = 'https://peer.example/posts/9';

	private RemoteInteractionEventFactory $factory;

	protected function setUp(): void
	{
		$this->factory = new RemoteInteractionEventFactory();
	}

	public function testALocalPostInteractionNamesTheAuthorAsStatusOwner(): void
	{
		$event = $this->factory->forLocalPost(
			$this->localPost(Visibility::Public),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			null,
			['alice', 'bob'],
			'2026-11-29T10:00:00Z',
		);

		self::assertNotNull($event);
		self::assertSame('status.interaction', $event->name);
		self::assertSame(StreamAudience::Public, $event->audience);
		self::assertSame('alice', $event->actorId);
		self::assertSame(['alice', 'bob'], $event->recipientIds);
		self::assertSame(
			[
				'status_id' => 'local-1',
				'actor_id' => self::REACTOR,
				'kind' => 'like',
				'removed' => false,
				'emoji' => null,
			],
			$event->payload,
		);
		self::assertSame('2026-11-29T10:00:00Z', $event->occurredAt);
	}

	public function testALocalPostAudienceMappingMatchesLifecycleEvents(): void
	{
		$unlisted = $this->factory->forLocalPost(
			$this->localPost(Visibility::Unlisted),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_REPLY,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		);
		$followers = $this->factory->forLocalPost(
			$this->localPost(Visibility::Followers),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_REPLY,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		);

		self::assertSame(StreamAudience::Followers, $unlisted?->audience);
		self::assertSame(StreamAudience::Followers, $followers?->audience);
	}

	public function testADirectLocalPostNeverStreamsAnInteraction(): void
	{
		self::assertNull($this->factory->forLocalPost(
			$this->localPost(Visibility::Direct),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		));
	}

	public function testARemoteTargetKeepsItsVerifiedAudience(): void
	{
		$event = $this->factory->forRemotePost(
			$this->remotePost(Visibility::Public),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_BOOST,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		);

		self::assertNotNull($event);
		self::assertSame('status.interaction', $event->name);
		self::assertSame(StreamAudience::Public, $event->audience);
		// The status owner stays the draft actor; the reactor is payload.
		self::assertSame('https://peer.example/@author', $event->actorId);
		self::assertSame(self::TARGET, $event->payload['status_id']);
		self::assertSame(self::REACTOR, $event->payload['actor_id']);
		self::assertSame('boost', $event->payload['kind']);
	}

	public function testARemoteTargetFailsClosedWithoutAVerifiedAudience(): void
	{
		self::assertNull($this->factory->forRemotePost(
			$this->remotePost(null),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		));
		self::assertNull($this->factory->forRemotePost(
			$this->remotePost(Visibility::Direct),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		));
		self::assertNull($this->factory->forRemotePost(
			$this->remotePost(Visibility::Public),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			null,
			[],
			'2026-11-29T10:00:00Z',
		));
	}

	public function testAnEmojiInteractionCarriesTheEmojiOnlyForItsKind(): void
	{
		$emoji = $this->factory->forLocalPost(
			$this->localPost(Visibility::Public),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_EMOJI,
			false,
			'🎉',
			['alice'],
			'2026-11-29T10:00:00Z',
		);
		$like = $this->factory->forLocalPost(
			$this->localPost(Visibility::Public),
			self::REACTOR,
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			'🎉',
			['alice'],
			'2026-11-29T10:00:00Z',
		);

		self::assertSame('🎉', $emoji?->payload['emoji']);
		self::assertNull($like?->payload['emoji']);
	}

	public function testUnknownKindsAndBlankActorsProduceNoEvent(): void
	{
		self::assertNull($this->factory->forLocalPost(
			$this->localPost(Visibility::Public),
			'',
			RemoteInteractionEventFactory::KIND_LIKE,
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		));
		self::assertNull($this->factory->forLocalPost(
			$this->localPost(Visibility::Public),
			self::REACTOR,
			'repost',
			false,
			null,
			['alice'],
			'2026-11-29T10:00:00Z',
		));
	}

	private function localPost(Visibility $visibility): Post
	{
		return new Post(
			'local-1',
			'alice',
			'hello',
			$visibility,
			Time::parse('2026-11-29T09:00:00Z'),
		);
	}

	private function remotePost(?Visibility $audience): RemotePost
	{
		return new RemotePost(
			activityId: 'https://peer.example/activities/7',
			objectId: self::TARGET,
			actorId: 'https://peer.example/@author',
			kind: RemotePostKind::Post,
			content: 'remote',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-29T09:00:00Z'),
			audience: $audience,
		);
	}
}
