<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

use function array_map;

/**
 * Team accounts, memberships, audit and delegations in SQL.
 *
 * The composite membership key is the upsert boundary; the audit table is
 * append-only by contract — nothing here updates or deletes an event.
 */
final class PdoTeamRepository implements TeamRepository
{
	private const ACCOUNT_COLUMNS = 'id, display_name, summary, avatar_url, header_url, created_at';

	private const MEMBERSHIP_COLUMNS = 'team_id, user_id, role, joined_at';

	private const AUDIT_COLUMNS = 'id, team_id, subject_user_id, actor_user_id, action, created_at';

	private const DELEGATION_COLUMNS = 'post_id, team_id, user_id, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function saveAccount(TeamAccount $account): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . TeamSchema::ACCOUNT_TABLE . ' (' . self::ACCOUNT_COLUMNS . ')'
				. ' VALUES (:id, :display_name, :summary, :avatar_url, :header_url, :created_at)',
				[
					'id' => $account->id,
					'display_name' => $account->displayName,
					'summary' => $account->summary,
					'avatar_url' => $account->avatarUrl,
					'header_url' => $account->headerUrl,
					'created_at' => Time::format($account->createdAt),
				],
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The team account could not be stored.', 0, $exception);
		}
	}

	public function findAccount(string $id): ?TeamAccount
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::ACCOUNT_COLUMNS . ' FROM ' . TeamSchema::ACCOUNT_TABLE . ' WHERE id = :id',
			['id' => $id],
		);

		return $row === null ? null : $this->accountFromRow($row);
	}

	public function saveMembership(TeamMembership $membership): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . TeamSchema::MEMBERSHIP_TABLE . ' (' . self::MEMBERSHIP_COLUMNS . ')'
				. ' VALUES (:team_id, :user_id, :role, :joined_at)'
				. ' ON CONFLICT (team_id, user_id) DO UPDATE SET'
				. ' role = excluded.role, joined_at = excluded.joined_at',
				[
					'team_id' => $membership->teamId,
					'user_id' => $membership->userId,
					'role' => $membership->role->value,
					'joined_at' => Time::format($membership->joinedAt),
				],
			);
		} catch (Throwable $exception) {
			// SQLite and PostgreSQL accept ON CONFLICT; MySQL needs the
			// INSERT ... ON DUPLICATE KEY form. Fall back to update-or-insert.
			try {
				$updated = $this->db->execute(
					'UPDATE ' . TeamSchema::MEMBERSHIP_TABLE
					. ' SET role = :role, joined_at = :joined_at'
					. ' WHERE team_id = :team_id AND user_id = :user_id',
					[
						'role' => $membership->role->value,
						'joined_at' => Time::format($membership->joinedAt),
						'team_id' => $membership->teamId,
						'user_id' => $membership->userId,
					],
				);

				if ($updated === 0) {
					$this->db->execute(
						'INSERT INTO ' . TeamSchema::MEMBERSHIP_TABLE . ' (' . self::MEMBERSHIP_COLUMNS . ')'
						. ' VALUES (:team_id, :user_id, :role, :joined_at)',
						[
							'team_id' => $membership->teamId,
							'user_id' => $membership->userId,
							'role' => $membership->role->value,
							'joined_at' => Time::format($membership->joinedAt),
						],
					);
				}
			} catch (Throwable $fallbackFailure) {
				throw new DatabaseException('The team membership could not be stored.', 0, $fallbackFailure);
			}
		}
	}

	public function findMembership(string $teamId, string $userId): ?TeamMembership
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::MEMBERSHIP_COLUMNS . ' FROM ' . TeamSchema::MEMBERSHIP_TABLE
			. ' WHERE team_id = :team_id AND user_id = :user_id',
			['team_id' => $teamId, 'user_id' => $userId],
		);

		return $row === null ? null : $this->membershipFromRow($row);
	}

	public function membershipsForTeam(string $teamId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::MEMBERSHIP_COLUMNS . ' FROM ' . TeamSchema::MEMBERSHIP_TABLE
			. ' WHERE team_id = :team_id ORDER BY joined_at, user_id',
			['team_id' => $teamId],
		);

		return array_map(fn (array $row): TeamMembership => $this->membershipFromRow($row), $rows);
	}

	public function membershipsForUser(string $userId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::MEMBERSHIP_COLUMNS . ' FROM ' . TeamSchema::MEMBERSHIP_TABLE
			. ' WHERE user_id = :user_id ORDER BY team_id',
			['user_id' => $userId],
		);

		return array_map(fn (array $row): TeamMembership => $this->membershipFromRow($row), $rows);
	}

	public function deleteMembership(string $teamId, string $userId): void
	{
		$this->db->execute(
			'DELETE FROM ' . TeamSchema::MEMBERSHIP_TABLE
			. ' WHERE team_id = :team_id AND user_id = :user_id',
			['team_id' => $teamId, 'user_id' => $userId],
		);
	}

	public function appendAudit(TeamAuditEvent $event): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . TeamSchema::AUDIT_TABLE . ' (' . self::AUDIT_COLUMNS . ')'
				. ' VALUES (:id, :team_id, :subject_user_id, :actor_user_id, :action, :created_at)',
				[
					'id' => $event->id,
					'team_id' => $event->teamId,
					'subject_user_id' => $event->subjectUserId,
					'actor_user_id' => $event->actorUserId,
					'action' => $event->action->value,
					'created_at' => Time::format($event->createdAt),
				],
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The team audit event could not be stored.', 0, $exception);
		}
	}

	public function auditForTeam(string $teamId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::AUDIT_COLUMNS . ' FROM ' . TeamSchema::AUDIT_TABLE
			. ' WHERE team_id = :team_id ORDER BY created_at DESC, id DESC',
			['team_id' => $teamId],
		);

		return array_map(fn (array $row): TeamAuditEvent => $this->auditFromRow($row), $rows);
	}

	public function recordDelegation(PostDelegation $delegation): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . TeamSchema::DELEGATION_TABLE . ' (' . self::DELEGATION_COLUMNS . ')'
				. ' VALUES (:post_id, :team_id, :user_id, :created_at)'
				. ' ON CONFLICT (post_id) DO UPDATE SET'
				. ' team_id = excluded.team_id, user_id = excluded.user_id,'
				. ' created_at = excluded.created_at',
				[
					'post_id' => $delegation->postId,
					'team_id' => $delegation->teamId,
					'user_id' => $delegation->userId,
					'created_at' => Time::format($delegation->createdAt),
				],
			);
		} catch (Throwable $exception) {
			// MySQL has no ON CONFLICT; fall back to update-or-insert.
			try {
				$updated = $this->db->execute(
					'UPDATE ' . TeamSchema::DELEGATION_TABLE
					. ' SET team_id = :team_id, user_id = :user_id, created_at = :created_at'
					. ' WHERE post_id = :post_id',
					[
						'team_id' => $delegation->teamId,
						'user_id' => $delegation->userId,
						'created_at' => Time::format($delegation->createdAt),
						'post_id' => $delegation->postId,
					],
				);

				if ($updated === 0) {
					$this->db->execute(
						'INSERT INTO ' . TeamSchema::DELEGATION_TABLE . ' (' . self::DELEGATION_COLUMNS . ')'
						. ' VALUES (:post_id, :team_id, :user_id, :created_at)',
						[
							'post_id' => $delegation->postId,
							'team_id' => $delegation->teamId,
							'user_id' => $delegation->userId,
							'created_at' => Time::format($delegation->createdAt),
						],
					);
				}
			} catch (Throwable $fallbackFailure) {
				throw new DatabaseException('The post delegation could not be stored.', 0, $fallbackFailure);
			}
		}
	}

	public function findDelegation(string $postId): ?PostDelegation
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::DELEGATION_COLUMNS . ' FROM ' . TeamSchema::DELEGATION_TABLE
			. ' WHERE post_id = :post_id',
			['post_id' => $postId],
		);

		if ($row === null) {
			return null;
		}

		return new PostDelegation(
			(string) $row['post_id'],
			(string) $row['team_id'],
			(string) $row['user_id'],
			$this->time($row['created_at']),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function accountFromRow(array $row): TeamAccount
	{
		return new TeamAccount(
			(string) $row['id'],
			(string) $row['display_name'],
			(string) $row['summary'],
			$row['avatar_url'] === null ? null : (string) $row['avatar_url'],
			$row['header_url'] === null ? null : (string) $row['header_url'],
			$this->time($row['created_at']),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function membershipFromRow(array $row): TeamMembership
	{
		return new TeamMembership(
			(string) $row['team_id'],
			(string) $row['user_id'],
			TeamRole::from((string) $row['role']),
			$this->time($row['joined_at']),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function auditFromRow(array $row): TeamAuditEvent
	{
		return new TeamAuditEvent(
			(string) $row['id'],
			(string) $row['team_id'],
			(string) $row['subject_user_id'],
			(string) $row['actor_user_id'],
			TeamAuditAction::from((string) $row['action']),
			$this->time($row['created_at']),
		);
	}

	private function time(mixed $value): DateTimeImmutable
	{
		return Time::parse((string) $value);
	}
}
