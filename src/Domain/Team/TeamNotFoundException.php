<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use RuntimeException;

/**
 * A team account was asked for that does not exist.
 *
 * Thrown instead of a forbidden answer so an unknown team id does not leak
 * whether the id belongs to another host's group naming.
 */
final class TeamNotFoundException extends RuntimeException
{
	public function __construct(
		public readonly string $teamId,
	) {
		parent::__construct('Team account not found: ' . $teamId);
	}
}
