<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use RuntimeException;

/**
 * The caller's membership does not allow the team action attempted.
 *
 * Covers both "not a member" and "member without the required role": the
 * distinction would tell an outsider which roles exist, and neither answer
 * changes what the caller may do.
 */
final class TeamAccessDeniedException extends RuntimeException
{
	public function __construct(
		public readonly string $teamId,
		public readonly string $userId,
	) {
		parent::__construct('User ' . $userId . ' may not act on team account ' . $teamId . '.');
	}
}
