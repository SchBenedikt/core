<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use Throwable;

use function intdiv;
use function max;
use function min;
use function random_int;

/**
 * The shared retry schedule of every {@see JobQueue} implementation.
 *
 * The delay doubles per attempt up to {@see InMemoryJobQueue::MAX_BACKOFF_SECONDS}
 * and is then jittered into the upper half of that window, so a fleet of
 * workers does not retry in lockstep after an outage. A peer-supplied
 * `Retry-After` ({@see RetryAfterAware}) is a floor, not a replacement: the
 * job waits at least as long as the peer asked, capped so a hostile or broken
 * header cannot park a job for months.
 */
final class JobBackoff
{
	/**
	 * Longest delay a `Retry-After` hint may impose.
	 */
	public const MAX_RETRY_AFTER_SECONDS = 86_400;

	private function __construct()
	{
	}

	/**
	 * The delay before the next attempt of a job that just failed its
	 * `$attempts`-th try (1-based, matching `Job::$attempts + 1`).
	 */
	public static function delay(int $attempts, Throwable $error): int
	{
		$ceiling = min(
			InMemoryJobQueue::MAX_BACKOFF_SECONDS,
			InMemoryJobQueue::BASE_BACKOFF_SECONDS * (2 ** max(0, $attempts - 1)),
		);

		// Equal jitter: somewhere in the upper half of the window. The lower
		// bound keeps a first retry meaningfully delayed even at the cap.
		$floor = intdiv($ceiling, 2);
		$delay = $floor + random_int(0, max(0, $ceiling - $floor));

		if ($error instanceof RetryAfterAware) {
			$delay = max($delay, min($error->retryAfterSeconds(), self::MAX_RETRY_AFTER_SECONDS));
		}

		return $delay;
	}
}
