<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\FollowDeliveryState;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobLifecycleObserver;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\ErrorRedactor;
use DateTimeImmutable;
use Throwable;

use function is_string;

/**
 * Advances the delivery diagnostics of outgoing Follow edges from worker
 * lifecycle events.
 *
 * Only `federation.follow` jobs carrying the `follow` operation move a row:
 * an Undo targets an edge that is already gone, and every other job type
 * shares the queue. The edge is keyed by the `follow_id` in the payload, so
 * a stale job for an unfollowed edge matches no row and cannot resurrect
 * delivery state. The repository's own transitions are idempotent, so a
 * retried observation after a worker restart cannot rewind an outcome.
 */
final class FollowDeliveryTracker implements JobLifecycleObserver
{
	public function __construct(
		private readonly FollowingRepository $following,
		private readonly Clock $clock,
	) {
	}

	public function reserved(Job $job): void
	{
		$this->update($job, FollowDeliveryState::Sending, $job->attempts + 1, null);
	}

	public function completed(Job $job): void
	{
		$this->update($job, FollowDeliveryState::Delivered, $job->attempts + 1, null);
	}

	public function failed(Job $job, Throwable $error): void
	{
		$this->update($job, FollowDeliveryState::Failing, $job->attempts + 1, $this->reason($error));
	}

	public function abandoned(Job $job): void
	{
		$this->update($job, FollowDeliveryState::Abandoned, null, null);
	}

	private function update(
		Job $job,
		FollowDeliveryState $state,
		?int $attempts,
		?string $error,
	): void {
		if ($job->type !== JobType::FEDERATION_FOLLOW) {
			return;
		}

		$followId = $job->payload['follow_id'] ?? null;
		$operation = $job->payload['operation'] ?? null;
		if (!is_string($followId) || $operation !== 'follow') {
			return;
		}

		$this->following->updateDelivery($followId, $state, $attempts, $error, $this->now());
	}

	/**
	 * The queue persists a sanitized reason on the job row; the edge mirrors
	 * it rather than the exception's full message, which can carry a
	 * response body.
	 */
	private function reason(Throwable $error): string
	{
		// Mirrors the queue's sanitized-label rule (see the docblock): the
		// raw message can carry a response body or a credentialed URL.
		return ErrorRedactor::text($error->getMessage(), 255);
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock->now();
	}
}
