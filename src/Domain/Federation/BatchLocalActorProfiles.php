<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Optional capability: answer local actor profiles for a page at once.
 *
 * Account projections resolve a profile per presented author through
 * {@see LocalActorProfileProvider::profile()}; host providers backed by
 * storage pay one read per author. Providers that can batch implement
 * this so a page loads once. Providers that do not keep working through
 * the per-user form — the capability is additive, never required (same
 * pattern as BatchBoostLookup).
 */
interface BatchLocalActorProfiles
{
	/**
	 * @param list<string> $userIds
	 * @return array<string, LocalActorProfile> keyed by user id; users without a profile are omitted
	 */
	public function profilesForUsers(array $userIds): array;
}
