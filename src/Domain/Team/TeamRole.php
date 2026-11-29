<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

/**
 * What a team membership lets its holder do.
 *
 * Roles are data, not host groups: the core stores them per membership so a
 * host can map its own group backend onto them without the core knowing the
 * host. `member` may publish as the team; `admin` may also manage the
 * roster; `owner` may additionally grant or revoke the owner role, which is
 * what keeps the last-owner guard meaningful.
 */
enum TeamRole: string
{
	case Owner = 'owner';
	case Admin = 'admin';
	case Member = 'member';

	/**
	 * Whether the role may add, re-role or remove other memberships.
	 */
	public function canManageMembers(): bool
	{
		return $this === self::Owner || $this === self::Admin;
	}

	/**
	 * Whether the role may grant or revoke {@see self::Owner} itself.
	 */
	public function canGrantOwner(): bool
	{
		return $this === self::Owner;
	}
}
