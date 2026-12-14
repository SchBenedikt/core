<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use DateTimeImmutable;

/**
 * A queue that can renew a reservation before its TTL expires.
 *
 * This is a capability on top of {@see JobQueue}, not part of it: a queue
 * that cannot renew keeps working exactly as before (its reservations are
 * still reclaimed after the TTL), so host implementations are not forced to
 * grow a method they cannot honour. A worker that reserves a batch and then
 * handles jobs one by one would otherwise lose the jobs still waiting in
 * the batch to TTL reclaim while an earlier job runs long.
 */
interface LeaseRenewableJobQueue extends JobQueue
{
	/**
	 * How old a reservation may get before the worker renews it instead of
	 * handling the job under a lease that is about to expire.
	 */
	public const RENEW_AFTER_SECONDS = 150;

	/**
	 * Renews the reservation held by `$job` to `$now`.
	 *
	 * @return ?Job the renewed copy (with `reservedAt` set to `$now`), or
	 *              null when the lease was lost — the job is no longer
	 *              reserved at the instant `$job` carries, was completed,
	 *              or was never reserved — and the caller must not handle,
	 *              complete, fail or dead-letter it
	 */
	public function renew(Job $job, DateTimeImmutable $now): ?Job;
}
