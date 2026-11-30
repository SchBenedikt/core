<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

/**
 * One page of an AppView actor search.
 *
 * `cursor` is opaque: pass it back unchanged to page forward. `null` means
 * the AppView has no further page.
 */
final readonly class AtprotoActorSearchPage
{
	/**
	 * @param list<AtprotoActorSearchResult> $actors
	 */
	public function __construct(
		public array $actors,
		public ?string $cursor,
	) {
	}
}
