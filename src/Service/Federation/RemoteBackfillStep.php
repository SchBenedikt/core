<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteBackfillCursor;

/**
 * The outcome of one bounded batch of a resumable outbox backfill.
 *
 * `cursor` is where the next batch resumes; `done` means the outbox had no
 * `next` page. The counters are this batch's deltas only — the durable
 * checkpoint accumulates them across batches.
 */
final readonly class RemoteBackfillStep
{
	public function __construct(
		public RemoteBackfillCursor $cursor,
		public bool $done,
		public int $pages,
		public int $items,
		public int $stored,
		public int $duplicates,
		public int $skipped,
	) {
	}
}
