<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Team\PostDelegation;
use AlohaSocial\Core\Domain\Team\TeamAccount;
use AlohaSocial\Core\Domain\Team\TeamAuditAction;
use AlohaSocial\Core\Domain\Team\TeamAuditEvent;
use AlohaSocial\Core\Domain\Team\TeamMembership;
use AlohaSocial\Core\Domain\Team\TeamRepository;
use AlohaSocial\Core\Domain\Team\TeamRole;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both team repositories must satisfy.
 *
 * Memberships are live rows: saving the same (team, user) pair replaces the
 * role, deleting removes it, and the audit trail is append-only and read
 * newest first. Delegations are keyed by post id and repeat idempotently.
 */
abstract class TeamRepositoryTestCase extends TestCase
{
	abstract protected function repository(): TeamRepository;

	public function testAccountsRoundTripAndRejectDuplicateIds(): void
	{
		$repository = $this->repository();
		$account = $this->account('marketing', '2026-11-11T10:00:00Z');

		$repository->saveAccount($account);

		$stored = $repository->findAccount('marketing');
		self::assertNotNull($stored);
		self::assertSame('marketing', $stored->id);
		self::assertSame('Marketing', $stored->displayName);
		self::assertSame('Team account', $stored->summary);
		self::assertSame('https://social.example/avatars/m.png', $stored->avatarUrl);
		self::assertNull($stored->headerUrl);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($stored->createdAt));
		self::assertNull($repository->findAccount('unknown'));

		$this->expectException(DatabaseException::class);
		$repository->saveAccount($account);
	}

	public function testMembershipIsAnUpsertKeyedByTeamAndUser(): void
	{
		$repository = $this->repository();
		$repository->saveMembership($this->membership('marketing', 'alice', TeamRole::Member, '2026-11-11T10:00:00Z'));
		$repository->saveMembership($this->membership('marketing', 'bob', TeamRole::Admin, '2026-11-11T10:05:00Z'));

		$updated = $this->membership('marketing', 'alice', TeamRole::Admin, '2026-11-11T10:10:00Z');
		$repository->saveMembership($updated);

		$found = $repository->findMembership('marketing', 'alice');
		self::assertNotNull($found);
		self::assertSame(TeamRole::Admin, $found->role);
		self::assertSame('2026-11-11T10:10:00Z', Time::format($found->joinedAt));
		self::assertSame(TeamRole::Admin, $repository->findMembership('marketing', 'bob')?->role);
		self::assertNull($repository->findMembership('support', 'alice'));
	}

	public function testMembershipsAreListedPerTeamAndPerUser(): void
	{
		$repository = $this->repository();
		$repository->saveMembership($this->membership('marketing', 'alice', TeamRole::Owner, '2026-11-11T10:00:00Z'));
		$repository->saveMembership($this->membership('marketing', 'bob', TeamRole::Member, '2026-11-11T10:01:00Z'));
		$repository->saveMembership($this->membership('support', 'alice', TeamRole::Member, '2026-11-11T10:02:00Z'));

		self::assertSame(
			['alice', 'bob'],
			array_map(
				static fn (TeamMembership $m): string => $m->userId,
				$repository->membershipsForTeam('marketing'),
			),
		);
		self::assertSame(
			['marketing', 'support'],
			array_map(
				static fn (TeamMembership $m): string => $m->teamId,
				$repository->membershipsForUser('alice'),
			),
		);
	}

	public function testDeleteMembershipRemovesOnlyThatPair(): void
	{
		$repository = $this->repository();
		$repository->saveMembership($this->membership('marketing', 'alice', TeamRole::Member));
		$repository->saveMembership($this->membership('support', 'alice', TeamRole::Member));

		$repository->deleteMembership('marketing', 'alice');
		$repository->deleteMembership('marketing', 'alice');

		self::assertNull($repository->findMembership('marketing', 'alice'));
		self::assertNotNull($repository->findMembership('support', 'alice'));
	}

	public function testAuditIsAppendOnlyAndNewestFirst(): void
	{
		$repository = $this->repository();
		$repository->appendAudit($this->event('e1', 'marketing', 'alice', 'alice', TeamAuditAction::TeamCreated, '2026-11-11T10:00:00Z'));
		$repository->appendAudit($this->event('e2', 'marketing', 'bob', 'alice', TeamAuditAction::MemberAdded, '2026-11-11T10:01:00Z'));
		$repository->appendAudit($this->event('e3', 'support', 'carol', 'carol', TeamAuditAction::TeamCreated, '2026-11-11T10:02:00Z'));

		$events = $repository->auditForTeam('marketing');
		self::assertSame(['e2', 'e1'], array_map(static fn (TeamAuditEvent $e): string => $e->id, $events));
		self::assertSame(TeamAuditAction::MemberAdded, $events[0]->action);
		self::assertSame('bob', $events[0]->subjectUserId);
		self::assertSame('alice', $events[0]->actorUserId);
		self::assertSame([], $repository->auditForTeam('unknown'));
	}

	public function testDelegationIsKeyedByPostAndReplaysIdempotently(): void
	{
		$repository = $this->repository();
		$repository->recordDelegation(new PostDelegation('post-1', 'marketing', 'alice', Time::parse('2026-11-11T10:00:00Z')));
		$repository->recordDelegation(new PostDelegation('post-1', 'marketing', 'bob', Time::parse('2026-11-11T10:05:00Z')));
		$repository->recordDelegation(new PostDelegation('post-2', 'support', 'carol', Time::parse('2026-11-11T10:06:00Z')));

		$delegation = $repository->findDelegation('post-1');
		self::assertNotNull($delegation);
		self::assertSame('marketing', $delegation->teamId);
		self::assertSame('bob', $delegation->userId);
		self::assertSame('2026-11-11T10:05:00Z', Time::format($delegation->createdAt));
		self::assertNull($repository->findDelegation('post-9'));
	}

	private function account(string $id, string $createdAt): TeamAccount
	{
		return new TeamAccount(
			id: $id,
			displayName: 'Marketing',
			summary: 'Team account',
			avatarUrl: 'https://social.example/avatars/m.png',
			headerUrl: null,
			createdAt: Time::parse($createdAt),
		);
	}

	private function membership(
		string $teamId,
		string $userId,
		TeamRole $role,
		string $joinedAt = '2026-11-11T10:00:00Z',
	): TeamMembership {
		return new TeamMembership($teamId, $userId, $role, Time::parse($joinedAt));
	}

	private function event(
		string $id,
		string $teamId,
		string $subject,
		string $actor,
		TeamAuditAction $action,
		string $createdAt,
	): TeamAuditEvent {
		return new TeamAuditEvent($id, $teamId, $subject, $actor, $action, Time::parse($createdAt));
	}
}
