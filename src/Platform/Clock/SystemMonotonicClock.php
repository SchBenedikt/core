<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Platform\Clock;

use function hrtime;

/**
 * The process monotonic clock, in seconds.
 */
final class SystemMonotonicClock implements MonotonicClock
{
	public function monotonicSeconds(): float
	{
		return hrtime(true) / 1e9;
	}
}
