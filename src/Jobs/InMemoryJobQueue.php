<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

/**
 * A queue that lives in the process.
 *
 * It exists so the delivery path can be tested end to end without a
 * database, and it implements the same retry and dead-letter rules the
 * durable queue must implement.
 */
final class InMemoryJobQueue implements ImportableJobQueue, LeaseRenewableJobQueue
{
	/** After this many failed attempts a job is not retried again. */
	public const MAX_ATTEMPTS = 5;

	/**
	 * A reservation older than this is considered abandoned by a crashed
	 * worker and may be taken again — mirrors PdoJobQueue so both
	 * implementations reclaim (and fence) identically.
	 */
	public const RESERVATION_SECONDS = 300;

	/** The first retry waits this long; every further one doubles it. */
	public const BASE_BACKOFF_SECONDS = 30;

	public const MAX_BACKOFF_SECONDS = 3600;

	/**
	 * @var array<string, Job>
	 */
	private array $pending = [];

	/**
	 * @var array<string, Job>
	 */
	private array $reserved = [];

	/**
	 * @var array<string, Job>
	 */
	private array $dead = [];

	/** @var array<string, DateTimeImmutable> dead-letter times by job id */
	private array $deadAt = [];

	public function __construct(
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
	) {
	}

	public function push(
		string $type,
		array $payload,
		?DateTimeImmutable $availableAt = null,
		?JobSubject $subject = null,
	): Job {
		if (trim($type) === '') {
			throw new InvalidJobException(JobFailureCode::INVALID_TYPE, 'A job needs a type.');
		}

		$job = new Job(
			$this->ids->generate(),
			$type,
			$payload,
			Time::toSecondPrecision($availableAt ?? $this->clock->now()),
			0,
			$subject,
		);

		$this->pending[$job->id] = $job;

		return $job;
	}

	public function pushImported(Job $job, ?DateTimeImmutable $deadAt = null): bool
	{
		if (trim($job->type) === '') {
			throw new InvalidJobException(JobFailureCode::INVALID_TYPE, 'A job needs a type.');
		}
		if (isset($this->pending[$job->id]) || isset($this->reserved[$job->id]) || isset($this->dead[$job->id])) {
			return false;
		}

		$stored = new Job(
			$job->id,
			$job->type,
			$job->payload,
			Time::toSecondPrecision($job->availableAt),
			$job->attempts,
			$job->subject,
		);
		if ($deadAt !== null) {
			$this->dead[$job->id] = $stored;
			$this->deadAt[$job->id] = $deadAt;
		} else {
			$this->pending[$job->id] = $stored;
		}

		return true;
	}

	public function jobsForExport(): array
	{
		$jobs = [];
		foreach ([$this->pending, $this->reserved] as $group) {
			foreach ($group as $job) {
				$jobs[] = ['job' => $job, 'deadAt' => null];
			}
		}
		foreach ($this->dead as $job) {
			$jobs[] = ['job' => $job, 'deadAt' => $this->deadAt[$job->id] ?? null];
		}
		usort(
			$jobs,
			static fn (array $a, array $b): int => [$a['job']->availableAt, $a['job']->id] <=> [$b['job']->availableAt, $b['job']->id],
		);

		return $jobs;
	}

	public function reserve(int $limit, DateTimeImmutable $now): array
	{
		if ($limit < 1) {
			return [];
		}

		$reserved = [];
		$staleBefore = Time::toSecondPrecision($now->modify('-' . self::RESERVATION_SECONDS . ' seconds'));

		foreach ($this->ordered($staleBefore) as $job) {
			if (count($reserved) >= $limit) {
				break;
			}

			if ($job->availableAt > $now) {
				continue;
			}

			unset($this->pending[$job->id]);
			$reservedJob = new Job(
				$job->id,
				$job->type,
				$job->payload,
				$job->availableAt,
				$job->attempts,
				$job->subject,
				Time::toSecondPrecision($now),
			);
			$this->reserved[$job->id] = $reservedJob;
			$reserved[] = $reservedJob;
		}

		return $reserved;
	}

	public function renew(Job $job, DateTimeImmutable $now): ?Job
	{
		if ($job->reservedAt === null) {
			return null;
		}

		$stored = $this->reserved[$job->id] ?? null;
		if ($stored === null || $stored->reservedAt === null) {
			return null;
		}

		if (Time::format(Time::toSecondPrecision($stored->reservedAt)) !== Time::format(Time::toSecondPrecision($job->reservedAt))) {
			return null;
		}

		$renewed = new Job(
			$stored->id,
			$stored->type,
			$stored->payload,
			$stored->availableAt,
			$stored->attempts,
			$stored->subject,
			Time::toSecondPrecision($now),
		);
		$this->reserved[$job->id] = $renewed;

		return $renewed;
	}

	public function cancelBySubject(JobSubject $subject): int
	{
		$cancelled = 0;
		foreach ([$this->pending, $this->reserved] as $jobs) {
			foreach ($jobs as $id => $job) {
				if ($job->subject?->type === $subject->type && $job->subject->id === $subject->id) {
					unset($this->pending[$id], $this->reserved[$id]);
					$cancelled++;
				}
			}
		}

		return $cancelled;
	}

	public function complete(Job $job): void
	{
		if ($job->reservedAt !== null && !$this->isCurrentReservation($job)) {
			return;
		}

		unset($this->reserved[$job->id]);
	}

	public function deadLetter(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		if (!isset($this->reserved[$job->id])) {
			return;
		}

		if ($job->reservedAt !== null && !$this->isCurrentReservation($job)) {
			return;
		}

		unset($this->reserved[$job->id]);

		$this->dead[$job->id] = new Job(
			$job->id,
			$job->type,
			$job->payload,
			$job->availableAt,
			$job->attempts + 1,
			$job->subject,
		);
		$this->deadAt[$job->id] = $now;
	}

	public function fail(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		// Fencing, mirroring complete()/deadLetter(): a copy whose lease
		// was reclaimed must not reschedule or dead-letter the new
		// owner's reservation.
		if ($job->reservedAt !== null && !$this->isCurrentReservation($job)) {
			return;
		}

		unset($this->reserved[$job->id]);

		$attempts = $job->attempts + 1;
		$failed = new Job($job->id, $job->type, $job->payload, $job->availableAt, $attempts, $job->subject);

		if ($attempts >= self::MAX_ATTEMPTS) {
			$this->dead[$job->id] = $failed;
			$this->deadAt[$job->id] = $now;

			return;
		}

		$delay = JobBackoff::delay($attempts, $error);

		$this->pending[$job->id] = new Job(
			$job->id,
			$job->type,
			$job->payload,
			Time::toSecondPrecision($now->modify('+' . $delay . ' seconds')),
			$attempts,
			$job->subject,
		);
	}

	public function findDeadLettered(string $jobId): ?Job
	{
		return $this->dead[$jobId] ?? null;
	}

	public function retryDeadLetter(string $jobId, string $retriedBy, DateTimeImmutable $now): ?Job
	{
		$dead = $this->dead[$jobId] ?? null;
		if ($dead === null) {
			return null;
		}

		unset($this->dead[$jobId], $this->deadAt[$jobId]);

		$job = new Job(
			$dead->id,
			$dead->type,
			$dead->payload,
			Time::toSecondPrecision($now),
			0,
			$dead->subject,
		);
		$this->pending[$job->id] = $job;

		return $job;
	}

	/**
	 * The jobs waiting to run, in the order they will be handed out.
	 *
	 * @return list<Job>
	 */
	public function pending(): array
	{
		$staleBefore = Time::toSecondPrecision(
			$this->clock->now()->modify('-' . self::RESERVATION_SECONDS . ' seconds'),
		);

		return $this->ordered($staleBefore);
	}

	public function pendingCount(): int
	{
		return count($this->pending);
	}

	public function deadLetterCount(): int
	{
		return count($this->dead);
	}

	private function isCurrentReservation(Job $job): bool
	{
		$stored = $this->reserved[$job->id] ?? null;
		if ($stored === null || $stored->reservedAt === null || $job->reservedAt === null) {
			return false;
		}

		return Time::format(Time::toSecondPrecision($stored->reservedAt)) === Time::format(Time::toSecondPrecision($job->reservedAt));
	}

	/**
	 * @return list<Job>
	 */
	private function ordered(DateTimeImmutable $staleBefore): array
	{
		$jobs = array_values($this->pending);
		// Stale reservations are reclaimable exactly like the PDO queue:
		// a crashed worker's job becomes reservable again after the TTL.
		foreach ($this->reserved as $job) {
			if ($job->reservedAt !== null && $job->reservedAt <= $staleBefore) {
				$jobs[] = $job;
			}
		}
		usort($jobs, static function (Job $a, Job $b): int {
			$byTime = $a->availableAt <=> $b->availableAt;

			return $byTime !== 0 ? $byTime : strcmp($a->id, $b->id);
		});

		return $jobs;
	}
}
