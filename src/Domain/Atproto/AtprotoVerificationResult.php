<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * What one bounded verification pass over the pending destructive-hint
 * queue did.
 *
 * `applied` counts claims an authoritative source confirmed and the
 * importer then acted on; `retained` counts claims still awaiting or
 * failing confirmation. Nothing here is applied from the hint itself.
 */
final readonly class AtprotoVerificationResult
{
	public function __construct(
		public string $source,
		public int $applied,
		public int $retained,
	) {
	}
}
