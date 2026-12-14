<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Platform\Clock;

/**
 * A monotonic source of elapsed seconds, for measuring deadlines.
 *
 * Unlike {@see Clock}, this is not a wall-clock instant: the value only
 * measures duration, it never goes backwards, and it carries no timezone or
 * calendar meaning. Deadlines computed from it therefore survive wall-clock
 * adjustments.
 */
interface MonotonicClock
{
	public function monotonicSeconds(): float;
}
