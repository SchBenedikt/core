<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

/**
 * Host-owned list of local accounts that opted in to discovery.
 *
 * The core has no user table, so it cannot know which accounts exist or
 * which of them chose to be discoverable. This port is that projection:
 * the host answers with local account ids only — never remote actors,
 * whose enumeration would publish somebody else's users — already filtered
 * by the account's discoverability opt-out and ordered the way the host
 * wants the directory and suggestions ranked (for example by recent
 * activity). The core applies the per-reader rules on top: dismissed
 * suggestions, existing follows, blocks and mutes.
 *
 * Implementations must be cheap: they read stored data and never make a
 * remote network call while serving a page.
 */
interface DiscoverableAccountSource
{
	/**
	 * One deterministic page of the host's discoverable accounts.
	 *
	 * @return list<DiscoverableAccount>
	 */
	public function page(int $limit, int $offset): array;

	/**
	 * The total number of discoverable accounts, for the directory's `total`.
	 */
	public function count(): int;
}
