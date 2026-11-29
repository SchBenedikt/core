<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use InvalidArgumentException;

/**
 * Where a resumable outbox backfill stands inside one actor's collection.
 *
 * The cursor names the page currently being consumed and how many of its
 * `orderedItems` are already imported. `pageUrl` is always a URL that can be
 * fetched again: for an embedded `first` page it is the outbox URL itself and
 * `embedded` tells the reader to take the document's `first` member instead
 * of its `orderedItems`. `itemOffset` makes a run bounded: a batch that ends
 * mid-page resumes at the next unprocessed item instead of restarting the
 * page, and replaying items is safe because post storage is idempotent.
 */
final readonly class RemoteBackfillCursor
{
	public function __construct(
		public string $pageUrl,
		public bool $embedded,
		public int $itemOffset,
	) {
		if (trim($pageUrl) === '') {
			throw new InvalidArgumentException('A backfill cursor needs a page URL.');
		}

		if ($itemOffset < 0) {
			throw new InvalidArgumentException('A backfill cursor offset cannot be negative.');
		}
	}
}
