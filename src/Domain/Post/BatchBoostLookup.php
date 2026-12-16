<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

/**
 * Optional capability: load a page of boosts by id in one storage round
 * trip.
 *
 * Timeline classification resolves every boost entry on the page through
 * {@see BoostRepository::find()}, which costs one probe per boost. Host
 * repositories that can batch implement this so the page loads once;
 * hosts that do not keep working through the per-id form — the capability
 * is additive, never required (same pattern as BatchModerationPolicy).
 */
interface BatchBoostLookup
{
	/**
	 * @param list<string> $ids
	 * @return array<string, Boost> keyed by boost id; unknown ids are omitted
	 */
	public function findManyByIds(array $ids): array;
}
