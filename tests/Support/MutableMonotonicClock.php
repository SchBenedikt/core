<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Platform\Clock\MonotonicClock;
use InvalidArgumentException;

/**
 * A monotonic clock a test can move by hand.
 */
final class MutableMonotonicClock implements MonotonicClock
{
	public function __construct(
		private float $now = 1000.0,
	) {
	}

	public function monotonicSeconds(): float
	{
		return $this->now;
	}

	public function set(float $now): void
	{
		$this->now = $now;
	}

	/**
	 * @throws InvalidArgumentException when the offset would move time backwards
	 */
	public function advance(float $seconds): void
	{
		if ($seconds < 0.0) {
			throw new InvalidArgumentException('A monotonic clock only moves forward.');
		}

		$this->now += $seconds;
	}
}
