<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Optional capability: answer accepted-following counts for a page at once.
 *
 * Account projections ask for the following count per presented author;
 * the per-user form costs one storage probe per author. Host repositories
 * that can batch implement this so a page loads once. Hosts that do not
 * keep working through the per-user form — the capability is additive,
 * never required (same pattern as BatchBoostLookup).
 */
interface BatchFollowingCounts
{
	/**
	 * @param list<string> $userIds
	 * @return array<string, int> every requested id, with zero when the user follows nobody
	 */
	public function acceptedCountsForLocalUsers(array $userIds): array;
}
