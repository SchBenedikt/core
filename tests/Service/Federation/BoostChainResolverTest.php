<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Service\Federation\BoostChainResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class BoostChainResolverTest extends TestCase
{
	private InMemoryRemotePostRepository $posts;
	private BoostChainResolver $resolver;

	protected function setUp(): void
	{
		$this->posts = new InMemoryRemotePostRepository();
		$this->resolver = new BoostChainResolver($this->posts);
	}

	public function testAnUnknownIdResolvesToItself(): void
	{
		self::assertSame('https://peer.example/notes/1', $this->resolver->resolve('https://peer.example/notes/1'));
	}

	public function testAPostActivityIdResolvesToItself(): void
	{
		$this->posts->insert($this->post('https://peer.example/activities/create-1', 'https://peer.example/notes/1', RemotePostKind::Post));

		self::assertSame('https://peer.example/activities/create-1', $this->resolver->resolve('https://peer.example/activities/create-1'));
	}

	public function testABoostOfABoostResolvesToTheRootObject(): void
	{
		// carol's Announce amplifies bob's Announce, which amplifies the post.
		$this->posts->insert($this->post('https://peer.example/activities/announce-bob', 'https://peer.example/notes/1', RemotePostKind::Boost));
		$this->posts->insert($this->post('https://peer.example/activities/announce-carol', 'https://peer.example/activities/announce-bob', RemotePostKind::Boost));

		self::assertSame('https://peer.example/notes/1', $this->resolver->resolve('https://peer.example/activities/announce-carol'));
		self::assertSame('https://peer.example/notes/1', $this->resolver->resolve('https://peer.example/activities/announce-bob'));
	}

	public function testADeletedBoostBreaksTheChain(): void
	{
		$deleted = $this->post('https://peer.example/activities/announce-bob', 'https://peer.example/notes/1', RemotePostKind::Boost);
		$this->posts->insert(new RemotePost(
			activityId: $deleted->activityId,
			objectId: $deleted->objectId,
			actorId: $deleted->actorId,
			kind: $deleted->kind,
			content: $deleted->content,
			contentWarning: null,
			publishedAt: $deleted->publishedAt,
			deletedAt: new DateTimeImmutable('2026-11-12T00:00:00Z'),
		));

		self::assertSame('https://peer.example/activities/announce-bob', $this->resolver->resolve('https://peer.example/activities/announce-bob'));
	}

	private function post(string $activityId, string $objectId, RemotePostKind $kind): RemotePost
	{
		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: 'https://peer.example/users/carol',
			kind: $kind,
			content: 'boosted',
			contentWarning: null,
			publishedAt: new DateTimeImmutable('2026-11-11T10:00:00Z'),
		);
	}
}
