<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * Host-owned storage for an AT Protocol OAuth session.
 *
 * The host stores access and refresh tokens in its secret store; the core does
 * not ship a credential table. `save()` replaces the previous session after a
 * successful rotation, so a crash cannot leave the old refresh token active
 * in the core's view.
 *
 * `saveIfUnchanged()` is the concurrency boundary: two workers may both
 * rotate the same expiring session, and only the first writer may replace
 * the stored row. A host with several workers should implement it as a
 * compare-and-swap (for example `UPDATE ... WHERE refresh_token =
 * :expected`); a single-worker host may implement it as find-then-save,
 * which keeps the old race but does not break.
 */
interface AtprotoSessionStore
{
	public function find(string $localUserId): ?AtprotoOAuthSession;

	public function save(string $localUserId, AtprotoOAuthSession $session): void;

	/**
	 * Replaces `expected` with `session` only when the stored session is
	 * still `expected`. Returns false when a concurrent writer already
	 * rotated the row; the caller then re-reads and uses the stored session.
	 */
	public function saveIfUnchanged(string $localUserId, AtprotoOAuthSession $expected, AtprotoOAuthSession $session): bool;
}
