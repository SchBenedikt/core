<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Account\InMemoryAccountEndorsementRepository;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\EndorsementService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Public account endorsements: featuring a followed account on the
 * viewer's profile.
 */
final class EndorsementServiceTest extends TestCase
{
	private const BASE_URL = 'https://social.example';

	private InMemoryAccountEndorsementRepository $endorsements;

	private InMemoryFollowerRepository $followers;

	private InMemoryFollowingRepository $following;

	private InMemoryBlockRepository $blocks;

	private InMemoryInboundBlockRepository $inboundBlocks;

	private ActivityFactory $activities;

	private EndorsementService $service;

	protected function setUp(): void
	{
		$this->endorsements = new InMemoryAccountEndorsementRepository();
		$this->followers = new InMemoryFollowerRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->inboundBlocks = new InMemoryInboundBlockRepository();
		$this->activities = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => self::BASE_URL],
		]));
		$this->service = new EndorsementService(
			$this->endorsements,
			$this->followers,
			$this->following,
			new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave']),
			$this->activities,
			new FrozenClock(Time::parse('2026-11-25T12:00:00Z')),
			new SequenceIdGenerator(),
			$this->blocks,
			$this->inboundBlocks,
		);
	}

	public function testEndorseRequiresAnAcceptedLocalFollow(): void
	{
		$this->localFollow('alice', 'bob');

		[$endorsement, $created] = $this->service->endorse('alice', 'bob');
		self::assertTrue($created);
		self::assertSame('bob', $endorsement->targetId);
		self::assertTrue($this->service->isEndorsed('alice', 'bob'));
		self::assertFalse($this->service->isEndorsed('bob', 'alice'));

		[$again, $createdAgain] = $this->service->endorse('alice', 'bob');
		self::assertFalse($createdAgain);
		self::assertSame($endorsement->id, $again->id);
	}

	public function testEndorseRefusesSelfAndUnfollowedTargets(): void
	{
		$this->localFollow('alice', 'bob');

		try {
			$this->service->endorse('alice', 'alice');
			self::fail('expected ValidationException');
		} catch (ValidationException) {
			self::addToAssertionCount(1);
		}

		try {
			$this->service->endorse('alice', 'carol');
			self::fail('expected ValidationException');
		} catch (ValidationException) {
			self::addToAssertionCount(1);
		}
	}

	public function testEndorseRefusesAPendingFollow(): void
	{
		$this->localFollow('alice', 'bob', FollowState::Pending);

		$this->expectException(ValidationException::class);
		$this->service->endorse('alice', 'bob');
	}

	public function testEndorseRemoteTargetRequiresAnAcceptedRemoteFollow(): void
	{
		$remote = 'https://remote.example/@erin';
		$this->remoteFollow('alice', $remote, FollowState::Pending);

		try {
			$this->service->endorse('alice', $remote);
			self::fail('expected ValidationException');
		} catch (ValidationException) {
		}

		$this->remoteFollow('alice', 'https://remote.example/@erin2', FollowState::Accepted);
		[$endorsement] = $this->service->endorse('alice', 'https://remote.example/@erin2');
		self::assertSame('https://remote.example/@erin2', $endorsement->targetId);
	}

	public function testEndorseRefusesBlockedPairs(): void
	{
		$this->localFollow('alice', 'bob');
		$this->blocks->insert(new Block('b1', 'alice', $this->activities->actorId('bob'), Time::parse('2026-11-11T10:00:00Z')));

		try {
			$this->service->endorse('alice', 'bob');
			self::fail('expected ValidationException');
		} catch (ValidationException) {
			self::addToAssertionCount(1);
		}
	}

	public function testEndorseRefusesWhenTheTargetBlockedTheViewer(): void
	{
		$this->localFollow('alice', 'bob');
		$this->inboundBlocks->block('alice', $this->activities->actorId('bob'), 'https://remote.example/block/1');

		$this->expectException(ValidationException::class);
		$this->service->endorse('alice', 'bob');
	}

	public function testUnendorseIsIdempotent(): void
	{
		$this->localFollow('alice', 'bob');
		$this->service->endorse('alice', 'bob');

		$this->service->unendorse('alice', 'bob');
		self::assertFalse($this->service->isEndorsed('alice', 'bob'));
		$this->service->unendorse('alice', 'bob');
		$this->service->unendorse('alice', 'carol');
	}

	public function testListIsNewestFirstAndOwnerScoped(): void
	{
		$this->localFollow('alice', 'bob', FollowState::Accepted, '2026-11-11T10:00:00Z');
		$this->localFollow('alice', 'carol', FollowState::Accepted, '2026-11-11T10:01:00Z');
		$this->localFollow('bob', 'dave', FollowState::Accepted, '2026-11-11T10:02:00Z');

		$this->service->endorse('alice', 'bob');
		$this->service->endorse('alice', 'carol');
		$this->service->endorse('bob', 'dave');

		self::assertCount(2, $this->service->list('alice', 40));
		self::assertSame('carol', $this->service->list('alice', 40)[0]->targetId);
		self::assertSame('bob', $this->service->list('alice', 40)[1]->targetId);
		self::assertSame(['dave'], array_map(
			static fn ($e): string => $e->targetId,
			$this->service->list('bob', 40),
		));
	}

	private function localFollow(string $follower, string $target, FollowState $state = FollowState::Accepted, string $at = '2026-11-11T10:00:00Z'): void
	{
		$this->followers->insert(new Follower(
			id: 'f-' . $follower . '-' . $target,
			localUserId: $target,
			actorId: $this->activities->actorId($follower),
			inboxUrl: self::BASE_URL . '/inbox',
			followedAt: Time::parse($at),
			local: true,
			state: $state,
		));
	}

	private function remoteFollow(string $user, string $actorId, FollowState $state): void
	{
		$this->following->insert(new FollowedActor(
			id: 'x-' . $user . '-' . md5($actorId),
			localUserId: $user,
			actorId: $actorId,
			inboxUrl: 'https://remote.example/inbox',
			followedAt: Time::parse('2026-11-11T10:00:00Z'),
			state: $state,
		));
	}
}
