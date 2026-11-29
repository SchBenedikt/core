<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Team;

use AlohaSocial\Core\Domain\Team\PostDelegation;
use AlohaSocial\Core\Domain\Team\TeamAccount;
use AlohaSocial\Core\Domain\Team\TeamAccessDeniedException;
use AlohaSocial\Core\Domain\Team\TeamAuditAction;
use AlohaSocial\Core\Domain\Team\TeamAuditEvent;
use AlohaSocial\Core\Domain\Team\TeamMembership;
use AlohaSocial\Core\Domain\Team\TeamNotFoundException;
use AlohaSocial\Core\Domain\Team\TeamRepository;
use AlohaSocial\Core\Domain\Team\TeamRole;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;

use function array_values;

/**
 * Team accounts: shared actor identities with a revocable, audited roster.
 *
 * Every rule lives here so a host only maps its group backend onto these
 * calls: membership is checked at send time ({@see self::requirePostAs()}),
 * roster changes need a manager role, the owner role can only be granted by
 * an owner, and a team always keeps at least one owner. Nothing here stores
 * or checks a password — publishing as a team is delegation through a live
 * membership row, never a shared credential.
 */
final class TeamService
{
	public function __construct(
		private readonly TeamRepository $teams,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
	) {
	}

	/**
	 * Creates the shared actor identity and makes `$creatorId` its owner.
	 *
	 * @throws ValidationException when the id is already taken or the input is invalid
	 */
	public function createTeam(
		string $creatorId,
		string $id,
		string $displayName,
		string $summary = '',
		?string $avatarUrl = null,
		?string $headerUrl = null,
	): TeamAccount {
		try {
			$account = new TeamAccount(
				id: $id,
				displayName: $displayName,
				summary: $summary,
				avatarUrl: $avatarUrl,
				headerUrl: $headerUrl,
				createdAt: Time::toSecondPrecision($this->clock->now()),
			);
		} catch (\InvalidArgumentException $exception) {
			throw new ValidationException(['team' => $exception->getMessage()], $exception->getMessage());
		}

		if ($this->teams->findAccount($account->id) !== null) {
			throw new ValidationException(['id' => 'A team account with this id already exists.']);
		}

		$now = Time::toSecondPrecision($this->clock->now());
		$this->teams->saveAccount($account);
		$this->teams->saveMembership(new TeamMembership($account->id, $creatorId, TeamRole::Owner, $now));
		$this->audit($account->id, $creatorId, $creatorId, TeamAuditAction::TeamCreated);

		return $account;
	}

	/**
	 * @throws TeamNotFoundException when no team account has this id
	 */
	public function account(string $id): TeamAccount
	{
		$account = $this->teams->findAccount($id);
		if ($account === null) {
			throw new TeamNotFoundException($id);
		}

		return $account;
	}

	/**
	 * The live membership of one user in one team, or null.
	 */
	public function membership(string $teamId, string $userId): ?TeamMembership
	{
		return $this->teams->findMembership($teamId, $userId);
	}

	/**
	 * Every team account the user may currently publish as.
	 *
	 * This is the "teams the viewer may post as right now" read: it joins
	 * live memberships to their accounts, so a revoked membership simply
	 * stops appearing.
	 *
	 * @return list<TeamAccount>
	 */
	public function teamsForUser(string $userId): array
	{
		$accounts = [];
		foreach ($this->teams->membershipsForUser($userId) as $membership) {
			$account = $this->teams->findAccount($membership->teamId);
			if ($account !== null) {
				$accounts[] = $account;
			}
		}

		return $accounts;
	}

	/**
	 * Whether the user may publish as the team at this moment.
	 *
	 * Deliberately a fresh read on every call: membership is checked at send
	 * time, so a revocation takes effect on the next post rather than at the
	 * next login.
	 */
	public function canPostAs(string $userId, string $teamId): bool
	{
		return $this->teams->findMembership($teamId, $userId) !== null;
	}

	/**
	 * The membership that authorizes a delegated publish.
	 *
	 * @throws TeamNotFoundException      when the team does not exist
	 * @throws TeamAccessDeniedException  when the user has no live membership
	 */
	public function requirePostAs(string $userId, string $teamId): TeamMembership
	{
		$this->account($teamId);

		$membership = $this->teams->findMembership($teamId, $userId);
		if ($membership === null) {
			throw new TeamAccessDeniedException($teamId, $userId);
		}

		return $membership;
	}

	/**
	 * Adds a member, or refreshes the role of an existing one.
	 *
	 * Only owner/admin members manage the roster, and only an owner may grant
	 * the owner role — otherwise any admin could mint a peer who can demote
	 * them. Re-adding a member is idempotent.
	 *
	 * @throws TeamAccessDeniedException when the caller may not manage members
	 */
	public function addMember(
		string $callerId,
		string $teamId,
		string $userId,
		TeamRole $role = TeamRole::Member,
	): TeamMembership {
		$this->requireManager($callerId, $teamId);

		if ($role === TeamRole::Owner && !$this->callerIsOwner($callerId, $teamId)) {
			throw new TeamAccessDeniedException($teamId, $callerId);
		}

		$existing = $this->teams->findMembership($teamId, $userId);
		$membership = new TeamMembership(
			teamId: $teamId,
			userId: $userId,
			role: $role,
			joinedAt: $existing?->joinedAt ?? Time::toSecondPrecision($this->clock->now()),
		);

		$this->teams->saveMembership($membership);
		if ($existing === null || $existing->role !== $role) {
			$this->audit(
				$teamId,
				$userId,
				$callerId,
				$existing === null ? TeamAuditAction::MemberAdded : TeamAuditAction::RoleChanged,
			);
		}

		return $membership;
	}

	/**
	 * Changes a member's role.
	 *
	 * The owner role follows the same grant rule as {@see self::addMember()},
	 * and the change may not leave the team without an owner.
	 *
	 * @throws TeamNotFoundException     when the team does not exist
	 * @throws TeamAccessDeniedException when the caller may not manage members
	 *                                   or the change would orphan the team
	 */
	public function changeRole(
		string $callerId,
		string $teamId,
		string $userId,
		TeamRole $role,
	): TeamMembership {
		$this->requireManager($callerId, $teamId);

		if ($role === TeamRole::Owner && !$this->callerIsOwner($callerId, $teamId)) {
			throw new TeamAccessDeniedException($teamId, $callerId);
		}

		$membership = $this->teams->findMembership($teamId, $userId);
		if ($membership === null) {
			throw new TeamAccessDeniedException($teamId, $userId);
		}

		if ($membership->role === TeamRole::Owner && $role !== TeamRole::Owner) {
			$this->requireAnotherOwner($teamId, $userId);
		}

		$updated = new TeamMembership($teamId, $userId, $role, $membership->joinedAt);
		$this->teams->saveMembership($updated);
		$this->audit($teamId, $userId, $callerId, TeamAuditAction::RoleChanged);

		return $updated;
	}

	/**
	 * Revokes a member's access to the team.
	 *
	 * The last owner cannot be revoked: a team with no owner could never be
	 * managed again.
	 *
	 * @throws TeamNotFoundException     when the team does not exist
	 * @throws TeamAccessDeniedException when the caller may not manage members
	 *                                   or the target is the last owner
	 */
	public function revokeMember(string $callerId, string $teamId, string $userId): void
	{
		$this->requireManager($callerId, $teamId);

		$membership = $this->teams->findMembership($teamId, $userId);
		if ($membership === null) {
			return;
		}

		if ($membership->role === TeamRole::Owner) {
			$this->requireAnotherOwner($teamId, $userId);
		}

		$this->teams->deleteMembership($teamId, $userId);
		$this->audit($teamId, $userId, $callerId, TeamAuditAction::MemberRevoked);
	}

	/**
	 * A member removes themselves. The last owner must hand the role over
	 * first, for the same reason {@see self::revokeMember()} refuses.
	 */
	public function leave(string $teamId, string $userId): void
	{
		$membership = $this->teams->findMembership($teamId, $userId);
		if ($membership === null) {
			return;
		}

		if ($membership->role === TeamRole::Owner) {
			$this->requireAnotherOwner($teamId, $userId);
		}

		$this->teams->deleteMembership($teamId, $userId);
		$this->audit($teamId, $userId, $userId, TeamAuditAction::MemberLeft);
	}

	/**
	 * The team's audit trail, newest first.
	 *
	 * @return list<TeamAuditEvent>
	 */
	public function auditForTeam(string $teamId): array
	{
		$this->account($teamId);

		return array_values($this->teams->auditForTeam($teamId));
	}

	/**
	 * Records which human member published a post as the team.
	 *
	 * Called after the post is stored, with the membership re-checked at that
	 * moment: a member revoked between the publish decision and the write is
	 * refused here rather than silently attributed.
	 *
	 * @throws TeamAccessDeniedException when the user has no live membership
	 */
	public function recordDelegation(string $postId, string $teamId, string $userId): PostDelegation
	{
		$this->requirePostAs($userId, $teamId);

		$delegation = new PostDelegation(
			postId: $postId,
			teamId: $teamId,
			userId: $userId,
			createdAt: Time::toSecondPrecision($this->clock->now()),
		);

		$this->teams->recordDelegation($delegation);
		$this->audit($teamId, $userId, $userId, TeamAuditAction::PostDelegated);

		return $delegation;
	}

	/**
	 * The preserved human author of a delegated post, if any.
	 */
	public function delegationForPost(string $postId): ?PostDelegation
	{
		return $this->teams->findDelegation($postId);
	}

	/**
	 * @throws TeamNotFoundException     when the team does not exist
	 * @throws TeamAccessDeniedException when the caller is not a manager
	 */
	private function requireManager(string $callerId, string $teamId): void
	{
		$this->account($teamId);

		$membership = $this->teams->findMembership($teamId, $callerId);
		if ($membership === null || !$membership->role->canManageMembers()) {
			throw new TeamAccessDeniedException($teamId, $callerId);
		}
	}

	private function callerIsOwner(string $callerId, string $teamId): bool
	{
		return $this->teams->findMembership($teamId, $callerId)?->role === TeamRole::Owner;
	}

	/**
	 * @throws TeamAccessDeniedException when `$userId` is the team's only owner
	 */
	private function requireAnotherOwner(string $teamId, string $userId): void
	{
		$owners = 0;
		foreach ($this->teams->membershipsForTeam($teamId) as $membership) {
			if ($membership->role === TeamRole::Owner && $membership->userId !== $userId) {
				$owners++;
			}
		}

		if ($owners === 0) {
			throw new TeamAccessDeniedException($teamId, $userId);
		}
	}

	private function audit(
		string $teamId,
		string $subjectUserId,
		string $actorUserId,
		TeamAuditAction $action,
	): void {
		$this->teams->appendAudit(new TeamAuditEvent(
			id: $this->ids->generate(),
			teamId: $teamId,
			subjectUserId: $subjectUserId,
			actorUserId: $actorUserId,
			action: $action,
			createdAt: Time::toSecondPrecision($this->clock->now()),
		));
	}
}
