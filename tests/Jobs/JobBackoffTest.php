<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Jobs;

use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobBackoff;
use AlohaSocial\Core\Jobs\RetryAfterAware;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The shared retry schedule: bounded exponential backoff with jitter, and a
 * peer's `Retry-After` honoured as a floor.
 */
final class JobBackoffTest extends TestCase
{
	public function testTheFirstRetryStaysInsideTheJitteredWindow(): void
	{
		$delays = [];
		for ($i = 0; $i < 50; $i++) {
			$delays[] = JobBackoff::delay(1, new RuntimeException('boom'));
		}

		self::assertGreaterThanOrEqual(intdiv(InMemoryJobQueue::BASE_BACKOFF_SECONDS, 2), min($delays));
		self::assertLessThanOrEqual(InMemoryJobQueue::BASE_BACKOFF_SECONDS, max($delays));
	}

	public function testLaterAttemptsGrowButStayCapped(): void
	{
		$first = JobBackoff::delay(1, new RuntimeException('boom'));
		$last = JobBackoff::delay(InMemoryJobQueue::MAX_ATTEMPTS, new RuntimeException('boom'));

		self::assertGreaterThanOrEqual($first, $last);
		self::assertLessThanOrEqual(InMemoryJobQueue::MAX_BACKOFF_SECONDS, $last);
	}

	public function testARetryAfterRaisesTheFloor(): void
	{
		$hinted = new class(500) extends RuntimeException implements RetryAfterAware {
			public function __construct(private readonly int $seconds)
			{
				parent::__construct('slow down');
			}

			public function retryAfterSeconds(): int
			{
				return $this->seconds;
			}
		};

		self::assertSame(500, JobBackoff::delay(1, $hinted));
		self::assertLessThanOrEqual(InMemoryJobQueue::BASE_BACKOFF_SECONDS, JobBackoff::delay(1, new RuntimeException('boom')));
	}

	public function testAnAbsurdRetryAfterIsCapped(): void
	{
		$hinted = new class(999_999_999) extends RuntimeException implements RetryAfterAware {
			public function __construct(private readonly int $seconds)
			{
				parent::__construct('absurd hint');
			}

			public function retryAfterSeconds(): int
			{
				return $this->seconds;
			}
		};

		self::assertSame(JobBackoff::MAX_RETRY_AFTER_SECONDS, JobBackoff::delay(1, $hinted));
	}
}
