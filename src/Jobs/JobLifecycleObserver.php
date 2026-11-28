<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use Throwable;

/**
 * Hears about the lifecycle of every job the worker touches.
 *
 * The queue itself keeps no history — a completed job is deleted — so a
 * feature that needs to know "did this delivery land" observes the worker
 * instead of polling the queue. Observers must be cheap and must never
 * throw: the worker calls them on the hot path of every job, and a broken
 * observer must not turn a delivered job into a retry.
 */
interface JobLifecycleObserver
{
	/**
	 * The job was reserved and its handler is about to run.
	 */
	public function reserved(Job $job): void;

	/**
	 * The handler returned: the job's side effect happened.
	 */
	public function completed(Job $job): void;

	/**
	 * The handler threw and the queue will retry the job.
	 */
	public function failed(Job $job, Throwable $error): void;

	/**
	 * The job will not run again: terminal error, or cancelled because its
	 * account is being deleted.
	 */
	public function abandoned(Job $job): void;
}
