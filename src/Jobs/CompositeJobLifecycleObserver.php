<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use Throwable;

/**
 * Fans one lifecycle point out to several observers.
 *
 * The worker accepts a single observer, but independent features each own
 * one: post deliveries and follow deliveries must not know about each
 * other. Every delegate still runs inside the worker's guarded observe()
 * call, so a broken observer cannot turn a delivered job into a retry.
 */
final class CompositeJobLifecycleObserver implements JobLifecycleObserver
{
	/**
	 * @param list<JobLifecycleObserver> $observers
	 */
	public function __construct(
		private readonly array $observers,
	) {
	}

	public function reserved(Job $job): void
	{
		foreach ($this->observers as $observer) {
			$observer->reserved($job);
		}
	}

	public function completed(Job $job): void
	{
		foreach ($this->observers as $observer) {
			$observer->completed($job);
		}
	}

	public function failed(Job $job, Throwable $error): void
	{
		foreach ($this->observers as $observer) {
			$observer->failed($job, $error);
		}
	}

	public function abandoned(Job $job): void
	{
		foreach ($this->observers as $observer) {
			$observer->abandoned($job);
		}
	}
}
