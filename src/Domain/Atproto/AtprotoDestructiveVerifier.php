<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;

/**
 * The authoritative re-check port for queued destructive hints.
 *
 * A host implements this against a source it trusts — typically an AppView
 * record read or the repository's own signed commit data — never against the
 * same unverified transport that produced the hint. `true` means the
 * destruction is confirmed and may be applied; `false` keeps the claim
 * pending. Implementations must be read-only: they never mutate the remote.
 */
interface AtprotoDestructiveVerifier
{
	/**
	 * Whether the record is confirmed deleted at the authoritative source.
	 */
	public function confirmsRecordDelete(
		string $source,
		string $did,
		string $collection,
		string $rkey,
		?string $cid,
	): bool;

	/**
	 * Whether the account is confirmed unavailable at the authoritative source.
	 */
	public function confirmsAccountUnavailable(string $source, string $did): bool;
}
