<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Moderation;

/**
 * Optional capability: answer the actor policy for a whole page at once.
 *
 * Timeline scans evaluate the policy per entry (author and boosted-object
 * author); the per-actor form costs two storage probes per check, which
 * dominates feed query counts. Policies that can batch implement this so
 * the scan loads once per page. Host policies that do not implement it
 * keep working through the per-actor form — the capability is additive,
 * never required.
 */
interface BatchModerationPolicy
{
	/**
	 * @param list<string> $actorIds
	 * @return array<string, bool> keyed by the actor ids exactly as passed
	 */
	public function allowsActors(array $actorIds): array;
}
