<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

/**
 * Per-reader persistence of dismissed account suggestions.
 *
 * A dismissal is private to its reader and suppresses the target from that
 * reader's suggestions only; the directory and other readers are unaffected.
 */
interface DismissedSuggestionRepository
{
	/**
	 * Stores the dismissal; repeating it is a successful no-op that refreshes
	 * the timestamp, matching the idempotent upsert of the other per-user
	 * stores.
	 */
	public function save(DismissedSuggestion $dismissal): void;

	/**
	 * The subset of `$targetIds` this reader already dismissed.
	 *
	 * The input is the bounded candidate page of one suggestions read, so
	 * the lookup stays a single indexed query instead of one per candidate.
	 *
	 * @param list<string> $targetIds
	 *
	 * @return list<string>
	 */
	public function dismissedAmong(string $userId, array $targetIds): array;
}
