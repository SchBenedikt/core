<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Optional capability: answer follower counts for a whole page at once.
 *
 * Account projections ask for accepted-follower counts per presented
 * author; the per-user form costs one storage probe per author. Host
 * repositories that can batch implement this so a page loads once per
 * count kind. Hosts that do not keep working through the per-user form —
 * the capability is additive, never required (same pattern as
 * BatchBoostLookup).
 */
interface BatchFollowerCounts
{
	/**
	 * @param list<string> $userIds
	 * @return array<string, int> every requested id, with zero when there are no accepted followers
	 */
	public function acceptedFollowersCountsForLocalUsers(array $userIds): array;

	/**
	 * @param list<string> $actorIds
	 * @return array<string, int> every requested id, with zero when no local account follows the actor
	 */
	public function localFollowingCountsForActors(array $actorIds): array;
}
