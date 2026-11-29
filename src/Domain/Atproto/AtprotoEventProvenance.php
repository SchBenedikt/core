<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * How much trust one event source's claims carry.
 *
 * `unverified` covers relay and Jetstream hints: the transport authenticated
 * nothing about the repository state, so a delete or takedown it reports is
 * only a hint. `signed_repo` is evidence verified against the repository's
 * own signed commit/MST data; `appview` is an authoritative AppView view.
 * Only the two verified tiers may drive destructive changes; anything else
 * is queued for re-check instead of being applied.
 */
enum AtprotoEventProvenance: string
{
	case Unverified = 'unverified';

	case SignedRepo = 'signed_repo';

	case AppView = 'appview';

	public function authoritative(): bool
	{
		return $this !== self::Unverified;
	}
}
