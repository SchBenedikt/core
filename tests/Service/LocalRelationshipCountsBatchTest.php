<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\CountingConnection;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * countsForUsers() must answer a page of follower/following counts in a
 * constant number of storage reads (one batched query per count kind)
 * with values identical to the per-user singular counts.
 */
final class LocalRelationshipCountsBatchTest extends TestCase
{
	public function testCountsForUsersBatchesAndMatchesSingularCounts(): void
	{
		$counting = new CountingConnection(TestDatabase::create());
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$ids = new SequenceIdGenerator('id-');
		$activities = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]));
		$followerEdges = new PdoFollowerRepository($counting);
		$followingEdges = new PdoFollowingRepository($counting);
		$followerService = new FollowerService($followerEdges, $clock, $ids);
		$followingService = new FollowingService($followingEdges, $clock, $ids, $activities, null);
		$service = new LocalRelationshipService(
			$followerEdges,
			$followingService,
			$followerService,
			new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave', 'erin']),
			$activities,
		);

		$now = Time::parse('2026-11-11T10:00:00Z');
		$carolActor = $activities->actorId('carol');
		// alice is followed by bob (remote) and carol (local); bob is
		// followed by carol (local). Pending edges never count.
		$followerEdges->insert(new Follower('f1', 'alice', 'https://remote.example/users/bob', 'https://remote.example/users/bob/inbox', $now));
		$followerEdges->insert(new Follower('f2', 'alice', $carolActor, 'https://social.example/@carol/inbox', $now, null, true));
		$followerEdges->insert(new Follower('f3', 'bob', $carolActor, 'https://social.example/@carol/inbox', $now, null, true));
		$followerEdges->insert(new Follower('f4', 'alice', 'https://remote.example/users/dave', 'https://remote.example/users/dave/inbox', $now, null, false, FollowState::Pending));
		$followingEdges->insert(new FollowedActor('g1', 'alice', 'https://remote.example/users/x', 'https://remote.example/users/x/inbox', $now, FollowState::Accepted));
		$followingEdges->insert(new FollowedActor('g2', 'alice', 'https://remote.example/users/y', 'https://remote.example/users/y/inbox', $now, FollowState::Accepted));
		$followingEdges->insert(new FollowedActor('g3', 'bob', 'https://remote.example/users/y', 'https://remote.example/users/y/inbox', $now, FollowState::Accepted));

		$users = ['alice', 'bob', 'carol', 'dave', 'erin'];
		$counting->reset();
		$counts = $service->countsForUsers($users);

		self::assertLessThanOrEqual(3, $counting->queries, 'one batched query per count kind for the whole page');
		self::assertSame(['followers' => 2, 'following' => 2], $counts['alice']);
		self::assertSame(['followers' => 1, 'following' => 1], $counts['bob']);
		self::assertSame(['followers' => 0, 'following' => 2], $counts['carol'], 'carol follows alice and bob locally');
		self::assertSame(['followers' => 0, 'following' => 0], $counts['dave']);
		self::assertSame(['followers' => 0, 'following' => 0], $counts['erin']);
		foreach ($users as $userId) {
			self::assertSame($service->followersCount($userId), $counts[$userId]['followers'], $userId . ' followers parity');
			self::assertSame($service->followingCount($userId), $counts[$userId]['following'], $userId . ' following parity');
		}
	}
}
