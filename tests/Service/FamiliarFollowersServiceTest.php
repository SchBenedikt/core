<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\FamiliarFollowersService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_merge;
use function md5;
use function range;

/**
 * Familiar followers: the overlap of the viewer's follow graph with a
 * target's follower graph, privacy-filtered.
 */
final class FamiliarFollowersServiceTest extends TestCase
{
	private const BASE_URL = 'https://social.example';

	private InMemoryFollowerRepository $followers;

	private InMemoryFollowingRepository $following;

	private InMemoryBlockRepository $blocks;

	private InMemoryInboundBlockRepository $inboundBlocks;

	private InMemoryMuteRepository $mutes;

	private InMemoryLocalActorProfileProvider $profiles;

	private ActivityFactory $activities;

	private FamiliarFollowersService $service;

	protected function setUp(): void
	{
		$this->followers = new InMemoryFollowerRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->inboundBlocks = new InMemoryInboundBlockRepository();
		$this->mutes = new InMemoryMuteRepository();
		$this->profiles = new InMemoryLocalActorProfileProvider();
		$this->activities = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => self::BASE_URL],
		]));
		$this->service = new FamiliarFollowersService(
			$this->followers,
			$this->following,
			new InMemoryActorDirectory(array_merge(
				['alice', 'bob', 'carol', 'dave', 'erin'],
				array_map(static fn (int $i): string => 'f' . $i, range(0, 12)),
			)),
			$this->activities,
			new FrozenClock(Time::parse('2026-11-25T12:00:00Z')),
			$this->blocks,
			$this->inboundBlocks,
			$this->mutes,
			$this->profiles,
		);
	}

	public function testFamiliarFollowersAreTheViewersFollowsThatAlsoFollowTheTarget(): void
	{
		// carol is followed by bob and dave; alice follows bob, carol and dave.
		$this->localFollow('bob', 'carol', '2026-11-11T10:00:00Z');
		$this->localFollow('dave', 'carol', '2026-11-11T10:01:00Z');
		$this->localFollow('alice', 'bob', '2026-11-11T09:00:00Z');
		$this->localFollow('alice', 'carol', '2026-11-11T09:01:00Z');
		$this->localFollow('alice', 'dave', '2026-11-11T09:02:00Z');
		$this->localFollow('alice', 'erin', '2026-11-11T09:03:00Z');

		// alice's own follow order is newest first: erin, dave, carol, bob.
		// erin does not follow carol, carol does not follow herself.
		self::assertSame(['dave', 'bob'], $this->service->familiarFor('alice', 'carol'));
	}

	public function testOwnProfileAndUnknownViewersAnswerEmpty(): void
	{
		$this->localFollow('bob', 'carol');

		self::assertSame([], $this->service->familiarFor('alice', 'alice'));
		self::assertSame([], $this->service->familiarFor('alice', ''));
		self::assertSame([], $this->service->familiarFor('mallory', 'carol'));
	}

	public function testRemoteTargetsUseTheOutgoingFollowGraph(): void
	{
		$remote = 'https://remote.example/@target';
		$this->remoteFollow('bob', $remote, FollowState::Accepted);
		$this->remoteFollow('carol', $remote, FollowState::Pending);
		$this->localFollow('alice', 'bob');
		$this->localFollow('alice', 'carol');

		// Only bob's accepted remote follow counts; carol's is pending.
		self::assertSame(['bob'], $this->service->familiarFor('alice', $remote));
	}

	public function testBlockedAndMutedCandidatesAreHidden(): void
	{
		$this->localFollow('bob', 'carol');
		$this->localFollow('dave', 'carol');
		$this->localFollow('alice', 'bob');
		$this->localFollow('alice', 'dave');

		$this->blocks->insert(new Block(
			'b1',
			'alice',
			$this->activities->actorId('bob'),
			Time::parse('2026-11-11T10:00:00Z'),
		));
		$this->mutes->save(new Mute(
			'alice',
			'dave',
			false,
			Time::parse('2026-11-11T10:00:00Z'),
		));

		self::assertSame([], $this->service->familiarFor('alice', 'carol'));
	}

	public function testTargetBlockedByViewerAnswersEmpty(): void
	{
		$this->localFollow('bob', 'carol');
		$this->localFollow('alice', 'bob');
		$this->blocks->insert(new Block(
			'b1',
			'alice',
			$this->activities->actorId('carol'),
			Time::parse('2026-11-11T10:00:00Z'),
		));

		self::assertSame([], $this->service->familiarFor('alice', 'carol'));
	}

	public function testHiddenCollectionsAnswerEmpty(): void
	{
		$this->localFollow('bob', 'carol');
		$this->localFollow('alice', 'bob');
		$this->profiles->put(new LocalActorProfile(
			userId: 'carol',
			displayName: 'Carol',
			summary: '',
			avatarUrl: null,
			headerUrl: null,
			attachmentUrls: [],
			fields: [],
			locked: false,
			hideCollections: true,
			updatedAt: Time::parse('2026-11-11T10:00:00Z'),
		));

		self::assertSame([], $this->service->familiarFor('alice', 'carol'));
	}

	public function testResultsAreCappedPerTarget(): void
	{
		for ($index = 0; $index < FamiliarFollowersService::MAX_ACCOUNTS_PER_TARGET + 3; $index++) {
			$user = 'f' . $index;
			$this->localFollow($user, 'carol', '2026-11-11T10:00:00Z');
			$this->localFollow('alice', $user, '2026-11-11T09:00:00Z');
		}

		self::assertCount(
			FamiliarFollowersService::MAX_ACCOUNTS_PER_TARGET,
			$this->service->familiarFor('alice', 'carol'),
		);
	}

	private function localFollow(string $follower, string $target, string $at = '2026-11-11T10:00:00Z'): void
	{
		$this->followers->insert(new Follower(
			id: 'f-' . $follower . '-' . $target,
			localUserId: $target,
			actorId: $this->activities->actorId($follower),
			inboxUrl: self::BASE_URL . '/inbox',
			followedAt: Time::parse($at),
			local: true,
			state: FollowState::Accepted,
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
