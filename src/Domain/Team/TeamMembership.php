<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * One user's current, revocable membership in a team account.
 *
 * A row exists only while the membership is live: revoking deletes it, and
 * the {@see TeamAuditEvent} trail keeps who left, when and on whose decision.
 * That is what makes "membership is checked at send time" cheap — an absent
 * row is a refused delegated publish.
 */
final readonly class TeamMembership
{
	public function __construct(
		public string $teamId,
		public string $userId,
		public TeamRole $role,
		public DateTimeImmutable $joinedAt,
	) {
		if (trim($teamId) === '' || mb_strlen($teamId) > TeamAccount::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('A team membership needs a bounded team id.');
		}

		if (trim($userId) === '' || mb_strlen($userId) > TeamAccount::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('A team membership needs a bounded user id.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'team_id' => $this->teamId,
			'user_id' => $this->userId,
			'role' => $this->role->value,
			'joined_at' => Time::format($this->joinedAt),
		];
	}
}
