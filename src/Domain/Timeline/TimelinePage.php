<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Domain\Post\TimelineCursor;

/**
 * One bounded slice of the home timeline.
 *
 * `entries` are the rows that survived instance moderation and boost
 * deduplication, `scanned` counts the raw repository rows examined to produce
 * them, `cursor` is the raw position to resume from and `exhausted` tells a
 * caller whether the timeline ran dry — a short page is not proof of
 * exhaustion while a scan budget is still in force.
 */
final readonly class TimelinePage
{
	/**
	 * @param list<TimelineEntry> $entries
	 */
	public function __construct(
		public array $entries,
		public int $scanned,
		public ?TimelineCursor $cursor,
		public bool $exhausted,
	) {
	}
}
