<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;

use function array_filter;
use function array_values;
use function usort;

/**
 * Team accounts, memberships, audit and delegations in memory, for tests
 * and the demo.
 */
final class InMemoryTeamRepository implements TeamRepository
{
	/**
	 * @var array<string, TeamAccount>
	 */
	private array $accounts = [];

	/**
	 * @var array<string, TeamMembership> keyed by team id and user id
	 */
	private array $memberships = [];

	/**
	 * @var list<TeamAuditEvent>
	 */
	private array $audit = [];

	/**
	 * @var array<string, PostDelegation> keyed by post id
	 */
	private array $delegations = [];

	public function saveAccount(TeamAccount $account): void
	{
		if (isset($this->accounts[$account->id])) {
			throw new DatabaseException('The team account id is already taken.');
		}

		$this->accounts[$account->id] = $account;
	}

	public function findAccount(string $id): ?TeamAccount
	{
		return $this->accounts[$id] ?? null;
	}

	public function saveMembership(TeamMembership $membership): void
	{
		$this->memberships[$this->membershipKey($membership->teamId, $membership->userId)] = $membership;
	}

	public function findMembership(string $teamId, string $userId): ?TeamMembership
	{
		return $this->memberships[$this->membershipKey($teamId, $userId)] ?? null;
	}

	public function membershipsForTeam(string $teamId): array
	{
		$memberships = [];
		foreach ($this->memberships as $membership) {
			if ($membership->teamId === $teamId) {
				$memberships[] = $membership;
			}
		}

		usort(
			$memberships,
			static fn (TeamMembership $a, TeamMembership $b): int => Time::format($a->joinedAt) <=> Time::format($b->joinedAt)
				?: $a->userId <=> $b->userId,
		);

		return $memberships;
	}

	public function membershipsForUser(string $userId): array
	{
		$memberships = [];
		foreach ($this->memberships as $membership) {
			if ($membership->userId === $userId) {
				$memberships[] = $membership;
			}
		}

		usort(
			$memberships,
			static fn (TeamMembership $a, TeamMembership $b): int => $a->teamId <=> $b->teamId,
		);

		return $memberships;
	}

	public function deleteMembership(string $teamId, string $userId): void
	{
		unset($this->memberships[$this->membershipKey($teamId, $userId)]);
	}

	public function appendAudit(TeamAuditEvent $event): void
	{
		$this->audit[] = $event;
	}

	public function auditForTeam(string $teamId): array
	{
		$events = array_values(array_filter(
			$this->audit,
			static fn (TeamAuditEvent $event): bool => $event->teamId === $teamId,
		));

		usort(
			$events,
			static fn (TeamAuditEvent $a, TeamAuditEvent $b): int => Time::format($b->createdAt) <=> Time::format($a->createdAt)
				?: $b->id <=> $a->id,
		);

		return $events;
	}

	public function recordDelegation(PostDelegation $delegation): void
	{
		$this->delegations[$delegation->postId] = $delegation;
	}

	public function findDelegation(string $postId): ?PostDelegation
	{
		return $this->delegations[$postId] ?? null;
	}

	private function membershipKey(string $teamId, string $userId): string
	{
		return $teamId . "\0" . $userId;
	}
}
