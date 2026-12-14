<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\LeaseRenewableJobQueue;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * A queue decorator that can fail exactly one push.
 *
 * Wrapped around the durable queue it reproduces the production failure the
 * transaction tests target: the Nth `push` throws after earlier pushes in
 * the same unit of work already wrote their rows, so only the transaction
 * boundary can keep the operation atomic. `arm()` also resets the counter,
 * which is how a replayed sequence measures how many pushes one operation
 * makes before choosing where to break it.
 */
final class FlakyJobQueue implements LeaseRenewableJobQueue
{
	private int $pushes = 0;

	private ?int $failAtPush = null;

	private bool $failed = false;

	public function __construct(
		private readonly JobQueue $inner,
	) {
	}

	/**
	 * Counts pushes from zero and arms the failure at the given 1-based
	 * push ordinal. A null ordinal disarms the queue.
	 */
	public function arm(?int $failAtPush): void
	{
		$this->pushes = 0;
		$this->failAtPush = $failAtPush;
		$this->failed = false;
	}

	public function pushes(): int
	{
		return $this->pushes;
	}

	public function push(
		string $type,
		array $payload,
		?DateTimeImmutable $availableAt = null,
		?JobSubject $subject = null,
	): Job {
		$this->pushes++;

		if (!$this->failed && $this->failAtPush !== null && $this->pushes === $this->failAtPush) {
			$this->failed = true;

			throw new RuntimeException('The injected queue failure at push ' . $this->pushes . '.');
		}

		return $this->inner->push($type, $payload, $availableAt, $subject);
	}

	public function cancelBySubject(JobSubject $subject): int
	{
		return $this->inner->cancelBySubject($subject);
	}

	public function reserve(int $limit, DateTimeImmutable $now): array
	{
		return $this->inner->reserve($limit, $now);
	}

	public function renew(Job $job, DateTimeImmutable $now): ?Job
	{
		// The capability survives decoration only when the wrapped queue
		// actually has it; a queue without renewable leases has no lease
		// to renew, which the worker treats as a lost lease.
		if (!$this->inner instanceof LeaseRenewableJobQueue) {
			return null;
		}

		return $this->inner->renew($job, $now);
	}

	public function complete(Job $job): void
	{
		$this->inner->complete($job);
	}

	public function fail(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		$this->inner->fail($job, $error, $now);
	}

	public function deadLetter(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		$this->inner->deadLetter($job, $error, $now);
	}

	public function findDeadLettered(string $jobId): ?Job
	{
		return $this->inner->findDeadLettered($jobId);
	}

	public function retryDeadLetter(string $jobId, string $retriedBy, DateTimeImmutable $now): ?Job
	{
		return $this->inner->retryDeadLetter($jobId, $retriedBy, $now);
	}

	public function pendingCount(): int
	{
		return $this->inner->pendingCount();
	}

	public function deadLetterCount(): int
	{
		return $this->inner->deadLetterCount();
	}
}
