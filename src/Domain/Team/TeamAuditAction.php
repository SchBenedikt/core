<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

/**
 * The auditable changes a team account records.
 *
 * Every mutation of the roster — and every delegated publish — writes one of
 * these, so "who could post as the team, and who let them" stays answerable
 * after the membership row itself is gone.
 */
enum TeamAuditAction: string
{
	case TeamCreated = 'team_created';
	case MemberAdded = 'member_added';
	case RoleChanged = 'role_changed';
	case MemberRevoked = 'member_revoked';
	case MemberLeft = 'member_left';
	case PostDelegated = 'post_delegated';
}
