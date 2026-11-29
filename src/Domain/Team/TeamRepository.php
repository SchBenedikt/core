<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

/**
 * Persistence of team accounts, memberships, the audit trail and the
 * delegation records that preserve a delegated post's human author.
 *
 * Memberships are live rows only: a revocation deletes the row and appends
 * an audit event, so `findMembership` answering null is the whole
 * authorization check a delegated publish needs.
 */
interface TeamRepository
{
	/**
	 * Stores a new team account.
	 *
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the id is taken
	 */
	public function saveAccount(TeamAccount $account): void;

	public function findAccount(string $id): ?TeamAccount;

	/**
	 * Inserts or replaces the live membership of one user in one team.
	 */
	public function saveMembership(TeamMembership $membership): void;

	public function findMembership(string $teamId, string $userId): ?TeamMembership;

	/**
	 * Every live membership of a team.
	 *
	 * @return list<TeamMembership>
	 */
	public function membershipsForTeam(string $teamId): array;

	/**
	 * Every live membership of one user, across teams.
	 *
	 * @return list<TeamMembership>
	 */
	public function membershipsForUser(string $userId): array;

	/**
	 * Removes the live membership; an absent row is a no-op.
	 */
	public function deleteMembership(string $teamId, string $userId): void;

	public function appendAudit(TeamAuditEvent $event): void;

	/**
	 * The team's audit trail, newest first.
	 *
	 * @return list<TeamAuditEvent>
	 */
	public function auditForTeam(string $teamId): array;

	/**
	 * Records which human member published a post as the team.
	 *
	 * Repeating the same post id refreshes the row instead of failing, so a
	 * retried delegated write stays idempotent.
	 */
	public function recordDelegation(PostDelegation $delegation): void;

	public function findDelegation(string $postId): ?PostDelegation;
}
