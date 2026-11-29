<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Team\InMemoryTeamRepository;
use AlohaSocial\Core\Domain\Team\TeamAccessDeniedException;
use AlohaSocial\Core\Domain\Team\TeamAuditAction;
use AlohaSocial\Core\Domain\Team\TeamNotFoundException;
use AlohaSocial\Core\Domain\Team\TeamRole;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Team\TeamService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

final class TeamServiceTest extends TestCase
{
	private InMemoryTeamRepository $repository;

	private FrozenClock $clock;

	private TeamService $service;

	protected function setUp(): void
	{
		$this->repository = new InMemoryTeamRepository();
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->service = new TeamService($this->repository, $this->clock, new SequenceIdGenerator('audit-'));
	}

	public function testCreateTeamMakesTheCreatorOwnerAndAuditsIt(): void
	{
		$account = $this->service->createTeam('alice', 'marketing', 'Marketing');

		self::assertSame('marketing', $account->id);
		self::assertSame(TeamRole::Owner, $this->service->membership('marketing', 'alice')?->role);
		self::assertTrue($this->service->canPostAs('alice', 'marketing'));

		$events = $this->service->auditForTeam('marketing');
		self::assertCount(1, $events);
		self::assertSame(TeamAuditAction::TeamCreated, $events[0]->action);
		self::assertSame('alice', $events[0]->actorUserId);
	}

	public function testDuplicateTeamIdIsRejected(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');

		$this->expectException(ValidationException::class);
		$this->service->createTeam('bob', 'marketing', 'Again');
	}

	public function testTeamsForUserListsOnlyLiveMemberships(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->createTeam('bob', 'support', 'Support');
		$this->service->addMember('bob', 'support', 'alice');

		self::assertSame(
			['marketing', 'support'],
			array_map(
				static fn ($account): string => $account->id,
				$this->service->teamsForUser('alice'),
			),
		);

		$this->service->revokeMember('bob', 'support', 'alice');

		self::assertSame(
			['marketing'],
			array_map(
				static fn ($account): string => $account->id,
				$this->service->teamsForUser('alice'),
			),
		);
	}

	public function testRequirePostAsFailsClosed(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'bob');

		$this->expectException(TeamAccessDeniedException::class);
		$this->service->requirePostAs('carol', 'marketing');
	}

	public function testRequirePostAsOnAnUnknownTeamIsNotFound(): void
	{
		$this->expectException(TeamNotFoundException::class);
		$this->service->requirePostAs('alice', 'missing');
	}

	public function testRevokedMemberMayNoLongerPostAsTheTeam(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'bob');
		self::assertTrue($this->service->canPostAs('bob', 'marketing'));

		$this->service->revokeMember('alice', 'marketing', 'bob');

		self::assertFalse($this->service->canPostAs('bob', 'marketing'));
		self::assertContains(
			TeamAuditAction::MemberRevoked,
			array_map(static fn ($event) => $event->action, $this->service->auditForTeam('marketing')),
		);
	}

	public function testOrdinaryMembersCannotManageTheRoster(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'bob');

		$this->expectException(TeamAccessDeniedException::class);
		$this->service->addMember('bob', 'marketing', 'carol');
	}

	public function testAdminsManageMembersButCannotGrantOwner(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'boss', TeamRole::Admin);
		$this->service->addMember('boss', 'marketing', 'carol');

		self::assertSame(TeamRole::Member, $this->service->membership('marketing', 'carol')?->role);

		$this->expectException(TeamAccessDeniedException::class);
		$this->service->addMember('boss', 'marketing', 'dave', TeamRole::Owner);
	}

	public function testTheLastOwnerCannotLoseTheRoleOrLeave(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');

		try {
			$this->service->changeRole('alice', 'marketing', 'alice', TeamRole::Member);
			self::fail('Expected the last-owner guard to refuse.');
		} catch (TeamAccessDeniedException) {
		}

		try {
			$this->service->revokeMember('alice', 'marketing', 'alice');
			self::fail('Expected the last-owner guard to refuse.');
		} catch (TeamAccessDeniedException) {
		}

		try {
			$this->service->leave('marketing', 'alice');
			self::fail('Expected the last-owner guard to refuse.');
		} catch (TeamAccessDeniedException) {
		}

		self::assertSame(TeamRole::Owner, $this->service->membership('marketing', 'alice')?->role);
	}

	public function testAnOwnerCanHandTheRoleOver(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'bob', TeamRole::Owner);

		$this->service->changeRole('alice', 'marketing', 'alice', TeamRole::Member);
		$this->service->leave('marketing', 'alice');

		self::assertNull($this->service->membership('marketing', 'alice'));
		self::assertSame(TeamRole::Owner, $this->service->membership('marketing', 'bob')?->role);
	}

	public function testRecordDelegationPreservesTheHumanAuthor(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'bob');

		$delegation = $this->service->recordDelegation('post-1', 'marketing', 'bob');

		self::assertSame('post-1', $delegation->postId);
		self::assertSame('bob', $delegation->userId);
		self::assertSame('marketing', $delegation->teamId);
		self::assertSame('bob', $this->service->delegationForPost('post-1')?->userId);
	}

	public function testRecordDelegationIsCheckedAtWriteTime(): void
	{
		$this->service->createTeam('alice', 'marketing', 'Marketing');
		$this->service->addMember('alice', 'marketing', 'bob');
		$this->service->revokeMember('alice', 'marketing', 'bob');

		$this->expectException(TeamAccessDeniedException::class);
		$this->service->recordDelegation('post-1', 'marketing', 'bob');
	}

	public function testUnknownTeamActionsAreNotFound(): void
	{
		$this->expectException(TeamNotFoundException::class);
		$this->service->auditForTeam('missing');
	}
}
