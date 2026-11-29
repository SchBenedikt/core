<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

/**
 * A failure that knows how long the peer asked us to wait.
 *
 * A handler that receives an HTTP 429 (or a 503 carrying `Retry-After`)
 * reports the peer's delay on the exception; the queue then schedules the
 * next attempt no earlier than that, on top of its own backoff. Implemented
 * by transport-level failures only — a terminal error never reaches `fail()`.
 */
interface RetryAfterAware
{
	/**
	 * Seconds the peer asked for, or 0 when it gave none.
	 */
	public function retryAfterSeconds(): int;
}
