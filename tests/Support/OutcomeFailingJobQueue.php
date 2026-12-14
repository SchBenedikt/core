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
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Delegates to a real queue but can be told to throw when the worker
 * records a fail or dead-letter outcome — the failure the worker must
 * isolate per job instead of aborting the batch.
 */
final class OutcomeFailingJobQueue implements JobQueue
{
	public bool $throwOnFail = false;

	public bool $throwOnDeadLetter = false;

	public function __construct(
		private readonly JobQueue $inner,
	) {
	}

	public function push(
		string $type,
		array $payload,
		?DateTimeImmutable $availableAt = null,
		?JobSubject $subject = null,
	): Job {
		return $this->inner->push($type, $payload, $availableAt, $subject);
	}

	public function reserve(int $limit, DateTimeImmutable $now): array
	{
		return $this->inner->reserve($limit, $now);
	}

	public function complete(Job $job): void
	{
		$this->inner->complete($job);
	}

	public function cancelBySubject(JobSubject $subject): int
	{
		return $this->inner->cancelBySubject($subject);
	}

	public function fail(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		if ($this->throwOnFail) {
			throw new RuntimeException('queue unavailable while recording failure');
		}

		$this->inner->fail($job, $error, $now);
	}

	public function deadLetter(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		if ($this->throwOnDeadLetter) {
			throw new RuntimeException('queue unavailable while dead-lettering');
		}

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
