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
 * One immutable audit entry: what changed, to whom, and who decided it.
 *
 * `subjectUserId` is the member (or, for a delegation, the human author) the
 * event is about; `actorUserId` is the account that performed it. They differ
 * for a manager editing somebody else and coincide for a self-service leave.
 */
final readonly class TeamAuditEvent
{
	public function __construct(
		public string $id,
		public string $teamId,
		public string $subjectUserId,
		public string $actorUserId,
		public TeamAuditAction $action,
		public DateTimeImmutable $createdAt,
	) {
		if (trim($id) === '' || mb_strlen($id) > 64) {
			throw new InvalidArgumentException('A team audit event needs a bounded id.');
		}

		foreach (['team id' => $teamId, 'subject user id' => $subjectUserId, 'actor user id' => $actorUserId] as $label => $value) {
			if (trim($value) === '' || mb_strlen($value) > TeamAccount::MAX_ID_LENGTH) {
				throw new InvalidArgumentException('A team audit event needs a bounded ' . $label . '.');
			}
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'team_id' => $this->teamId,
			'subject_user_id' => $this->subjectUserId,
			'actor_user_id' => $this->actorUserId,
			'action' => $this->action->value,
			'created_at' => Time::format($this->createdAt),
		];
	}
}
