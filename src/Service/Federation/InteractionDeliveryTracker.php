<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobLifecycleObserver;
use AlohaSocial\Core\Platform\Clock\Clock;
use DateTimeImmutable;
use Throwable;

use function mb_strlen;
use function mb_substr;

/**
 * Advances the interaction-delivery store from worker lifecycle events.
 *
 * Only jobs whose id was recorded at enqueue time move a row; post
 * deliveries, follows and every other job type find no record and cost one
 * indexed miss. The store's own transitions are idempotent — and a
 * dispatch-time `dropped` outcome is terminal — so a retried observation
 * after a worker restart cannot resurrect or relabel a recorded outcome.
 */
final class InteractionDeliveryTracker implements JobLifecycleObserver
{
	public function __construct(
		private readonly InteractionDeliveryRepository $deliveries,
		private readonly Clock $clock,
	) {
	}

	public function reserved(Job $job): void
	{
		$this->deliveries->markSending($job->id, $job->attempts + 1, $this->now());
	}

	public function completed(Job $job): void
	{
		$this->deliveries->markDelivered($job->id, $job->attempts + 1, $this->now());
	}

	public function failed(Job $job, Throwable $error): void
	{
		$this->deliveries->markFailing($job->id, $job->attempts + 1, $this->reason($error), $this->now());
	}

	public function abandoned(Job $job): void
	{
		$this->deliveries->markAbandoned($job->id, null, $this->now());
	}

	/**
	 * The queue persists a sanitized reason on the job row; the delivery
	 * record mirrors it rather than the exception's full message, which can
	 * carry a response body.
	 */
	private function reason(Throwable $error): string
	{
		$message = $error->getMessage();

		return mb_strlen($message) > 255 ? mb_substr($message, 0, 255) : $message;
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock->now();
	}
}
