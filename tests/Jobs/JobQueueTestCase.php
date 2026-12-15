<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Jobs;

use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\InvalidJobException;
use AlohaSocial\Core\Jobs\JobBackoff;
use AlohaSocial\Core\Jobs\JobFailureCode;
use AlohaSocial\Core\Jobs\ImportableJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\RetryAfterAware;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The behaviour every JobQueue implementation has to share.
 *
 * The PDO adapter runs this against a real SQLite file; the in-memory adapter
 * has the same rules in its own focused tests.
 */
abstract class JobQueueTestCase extends TestCase
{
	abstract protected function queue(): JobQueue;

	abstract protected function clock(): FrozenClock;

	public function testPushImportedStoresTheJobAsIsAndRefusesDuplicates(): void
	{
		$queue = $this->queue();
		if (!$queue instanceof ImportableJobQueue) {
			self::markTestSkipped('This queue cannot import jobs (cutover capability).');
		}

		$job = new Job('imported-1', 'federation.deliver', ['activity' => ['id' => 'a1']], new \DateTimeImmutable('2026-11-11T10:00:00Z'), 2);
		self::assertTrue($queue->pushImported($job));
		self::assertSame(1, $queue->pendingCount());
		self::assertFalse($queue->pushImported($job));
		self::assertSame(1, $queue->pendingCount());

		$reserved = $queue->reserve(1, new \DateTimeImmutable('2026-11-11T10:00:00Z'));
		self::assertCount(1, $reserved);
		self::assertSame('imported-1', $reserved[0]->id);
		self::assertSame(2, $reserved[0]->attempts);
	}

	public function testPushImportedRestoresADeadLetteredJob(): void
	{
		$queue = $this->queue();
		if (!$queue instanceof ImportableJobQueue) {
			self::markTestSkipped('This queue cannot import jobs (cutover capability).');
		}

		$job = new Job('imported-2', 'federation.deliver', [], new \DateTimeImmutable('2026-11-11T10:00:00Z'), 5);
		self::assertTrue($queue->pushImported($job, new \DateTimeImmutable('2026-11-11T11:00:00Z')));

		self::assertSame(0, $queue->pendingCount());
		self::assertSame(1, $queue->deadLetterCount());
		self::assertNotNull($queue->findDeadLettered('imported-2'));
		self::assertFalse($queue->pushImported($job));
	}

	public function testJobsForExportListsPendingReservedAndDeadJobs(): void
	{
		$queue = $this->queue();
		if (!$queue instanceof ImportableJobQueue) {
			self::markTestSkipped('This queue cannot export jobs (cutover capability).');
		}

		self::assertSame([], $queue->jobsForExport());

		$pending = $queue->pushImported(new Job('export-pending', 'federation.deliver', ['activity' => ['id' => 'a1']], new \DateTimeImmutable('2026-11-11T10:00:00Z'), 2));
		self::assertTrue($pending);
		$queue->pushImported(new Job('export-dead', 'federation.deliver', [], new \DateTimeImmutable('2026-11-11T09:00:00Z'), 5), new \DateTimeImmutable('2026-11-11T11:00:00Z'));

		$exported = $queue->jobsForExport();
		self::assertCount(2, $exported);
		self::assertSame('export-dead', $exported[0]['job']->id);
		self::assertSame('2026-11-11T11:00:00Z', $exported[0]['deadAt']?->format('Y-m-d\TH:i:s\Z'));
		self::assertSame('export-pending', $exported[1]['job']->id);
		self::assertNull($exported[1]['deadAt']);
		self::assertSame(2, $exported[1]['job']->attempts);
	}

	public function testPushReturnsAPendingJob(): void
	{
		$job = $this->queue()->push('test', ['a' => 1]);

		self::assertNotSame('', $job->id);
		self::assertSame('test', $job->type);
		self::assertSame(['a' => 1], $job->payload);
		self::assertSame(0, $job->attempts);
		self::assertSame(1, $this->queue()->pendingCount());
	}

	public function testPushRefusesAnEmptyTypeWithAStableCode(): void
	{
		try {
			$this->queue()->push('  ', []);
			self::fail('Expected an invalid job error.');
		} catch (InvalidJobException $exception) {
			self::assertSame(JobFailureCode::INVALID_TYPE, $exception->errorCode);
		}
	}

	public function testCancelBySubjectRemovesPendingAndReservedJobsForThatAccount(): void
	{
		$this->queue()->push('account', [], null, JobSubject::account('alice'));
		$this->queue()->push('account', [], null, JobSubject::account('alice'));
		$this->queue()->push('other', [], null, JobSubject::account('bob'));
		$this->queue()->push('global', []);

		$reserved = $this->queue()->reserve(1, $this->clock()->now());
		self::assertCount(1, $reserved);
		self::assertSame(2, $this->queue()->cancelBySubject(JobSubject::account('alice')));
		self::assertSame(2, $this->queue()->pendingCount());
		self::assertSame(0, $this->queue()->cancelBySubject(JobSubject::account('alice')));

		$remaining = $this->queue()->reserve(10, $this->clock()->now());
		self::assertCount(2, $remaining);
		foreach ($remaining as $job) {
			self::assertNotSame('alice', $job->subject?->id);
		}
	}

	public function testSubjectRefSurvivesReserveAndPlainCancellationStillMatches(): void
	{
		$subject = JobSubject::account('alice')->withRef('post-1|did:plc:alice123');
		$this->queue()->push('publish', [], null, $subject);

		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		self::assertCount(1, $reserved);
		self::assertSame('alice', $reserved[0]->subject?->id);
		self::assertSame('post-1|did:plc:alice123', $reserved[0]->subject?->ref);
		// Account erasure cancels by the plain subject, ref included.
		self::assertSame(1, $this->queue()->cancelBySubject(JobSubject::account('alice')));
	}

	public function testReserveReturnsOnlyDueJobs(): void
	{
		$this->queue()->push('now', []);
		$this->queue()->push('later', [], Time::parse('2026-11-11T10:10:00Z'));

		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		self::assertCount(1, $reserved);
		self::assertSame('now', $reserved[0]->type);
	}

	public function testReserveRespectsTheLimit(): void
	{
		$this->queue()->push('a', []);
		$this->queue()->push('b', []);
		$this->queue()->push('c', []);

		self::assertCount(2, $this->queue()->reserve(2, $this->clock()->now()));
		self::assertSame(1, $this->queue()->pendingCount());
	}

	public function testAReservedJobIsNotHandedOutTwice(): void
	{
		$this->queue()->push('a', []);

		$this->queue()->reserve(10, $this->clock()->now());

		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testCompleteDropsTheReservation(): void
	{
		$this->queue()->push('a', []);
		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		$this->queue()->complete($reserved[0]);

		self::assertSame(0, $this->queue()->pendingCount());
		self::assertSame(0, $this->queue()->deadLetterCount());
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testCompleteOfAnUnreservedJobDoesNotRemoveIt(): void
	{
		$job = $this->queue()->push('a', []);

		$this->queue()->complete($job);

		self::assertSame(1, $this->queue()->pendingCount());
		$this->assertCount(1, $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testDeadLetterOfAnUnreservedJobDoesNotRescheduleOrDropIt(): void
	{
		$job = $this->queue()->push('a', []);

		$this->queue()->deadLetter($job, new RuntimeException('stale worker'), $this->clock()->now());

		self::assertSame(1, $this->queue()->pendingCount());
		self::assertSame(0, $this->queue()->deadLetterCount());
		self::assertCount(1, $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testDeadLetterIsImmediateAndIdempotent(): void
	{
		$this->queue()->push('a', []);
		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		$this->queue()->deadLetter($reserved[0], new RuntimeException('terminal'), $this->clock()->now());
		$this->queue()->deadLetter($reserved[0], new RuntimeException('terminal'), $this->clock()->now());

		self::assertSame(0, $this->queue()->pendingCount());
		self::assertSame(1, $this->queue()->deadLetterCount());
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testFailOfAStaleReservationDoesNotDisturbTheNewOwner(): void
	{
		$this->queue()->push('a', []);
		$stale = $this->queue()->reserve(10, $this->clock()->now())[0];

		// Past the reservation TTL another worker reclaims the job.
		$this->clock()->advance(InMemoryJobQueue::RESERVATION_SECONDS + 1);
		$owner = $this->queue()->reserve(10, $this->clock()->now());
		self::assertCount(1, $owner);

		// The stale owner's late fail must not reschedule, dead-letter
		// or otherwise touch the new owner's reservation.
		$this->queue()->fail($stale, new RuntimeException('late failure from the stale owner'), $this->clock()->now());

		self::assertSame(0, $this->queue()->pendingCount());
		self::assertSame(0, $this->queue()->deadLetterCount());
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()), 'still owned by the new worker');

		$this->queue()->complete($owner[0]);
		self::assertSame(0, $this->queue()->pendingCount());
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testFailReschedulesWithBackoff(): void
	{
		$this->queue()->push('a', []);
		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		$this->queue()->fail($reserved[0], new RuntimeException('boom'), $this->clock()->now());

		self::assertSame(1, $this->queue()->pendingCount());
		self::assertSame(0, $this->queue()->deadLetterCount());

		// The jittered delay lands in the upper half of the backoff window:
		// never before half of it, always by the full amount.
		$this->clock()->advance(intdiv(InMemoryJobQueue::BASE_BACKOFF_SECONDS, 2) - 1);
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));

		$this->clock()->advance(InMemoryJobQueue::BASE_BACKOFF_SECONDS);
		$retried = $this->queue()->reserve(10, $this->clock()->now());

		self::assertCount(1, $retried);
		self::assertSame(1, $retried[0]->attempts);
	}

	public function testFailHonorsAPeersRetryAfter(): void
	{
		$this->queue()->push('a', []);
		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		$this->queue()->fail(
			$reserved[0],
			new class(7200) extends RuntimeException implements RetryAfterAware {
				public function __construct(private readonly int $seconds)
				{
					parent::__construct('slow down');
				}

				public function retryAfterSeconds(): int
				{
					return $this->seconds;
				}
			},
			$this->clock()->now(),
		);

		// Past the ordinary backoff ceiling but short of the peer's request.
		$this->clock()->advance(InMemoryJobQueue::MAX_BACKOFF_SECONDS);
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));

		$this->clock()->advance(7200 - InMemoryJobQueue::MAX_BACKOFF_SECONDS);
		self::assertCount(1, $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testFailCapsAnAbsurdRetryAfter(): void
	{
		$this->queue()->push('a', []);
		$reserved = $this->queue()->reserve(10, $this->clock()->now());

		$this->queue()->fail(
			$reserved[0],
			new class(999_999_999) extends RuntimeException implements RetryAfterAware {
				public function __construct(private readonly int $seconds)
				{
					parent::__construct('absurd hint');
				}

				public function retryAfterSeconds(): int
				{
					return $this->seconds;
				}
			},
			$this->clock()->now(),
		);

		$this->clock()->advance(JobBackoff::MAX_RETRY_AFTER_SECONDS - 1);
		self::assertSame([], $this->queue()->reserve(10, $this->clock()->now()));

		$this->clock()->advance(1);
		self::assertCount(1, $this->queue()->reserve(10, $this->clock()->now()));
	}

	public function testFailDeadLettersAtTheCeiling(): void
	{
		$this->queue()->push('a', []);

		for ($attempt = 1; $attempt <= InMemoryJobQueue::MAX_ATTEMPTS; $attempt++) {
			$reserved = $this->queue()->reserve(10, $this->clock()->now());
			self::assertCount(1, $reserved, 'attempt ' . $attempt . ' should find the retried job');

			$this->queue()->fail($reserved[0], new RuntimeException('boom'), $this->clock()->now());
			$this->clock()->advance(InMemoryJobQueue::MAX_BACKOFF_SECONDS);
		}

		self::assertSame(0, $this->queue()->pendingCount());
		self::assertSame(1, $this->queue()->deadLetterCount());
	}

	public function testFindDeadLetteredFindsOnlyDeadRows(): void
	{
		$pending = $this->queue()->push('pending', []);
		$this->queue()->push('dead', []);

		$reserved = $this->queue()->reserve(10, $this->clock()->now());
		self::assertCount(2, $reserved);
		$deadJob = $reserved[0]->type === 'dead' ? $reserved[0] : $reserved[1];
		$this->queue()->deadLetter($deadJob, new RuntimeException('terminal'), $this->clock()->now());

		self::assertNull($this->queue()->findDeadLettered($pending->id));
		self::assertNull($this->queue()->findDeadLettered('no-such-job'));

		$found = $this->queue()->findDeadLettered($deadJob->id);
		self::assertNotNull($found);
		self::assertSame($deadJob->id, $found->id);
		self::assertSame('dead', $found->type);
	}

	public function testRetryDeadLetterRevivesTheSameJobWithAFreshAttemptBudget(): void
	{
		$this->queue()->push('a', [], null, JobSubject::account('alice'));

		$reserved = $this->queue()->reserve(10, $this->clock()->now());
		$job = $reserved[0];
		$this->queue()->deadLetter($job, new RuntimeException('terminal'), $this->clock()->now());

		self::assertSame(0, $this->queue()->pendingCount());
		self::assertSame(1, $this->queue()->deadLetterCount());

		$revived = $this->queue()->retryDeadLetter($job->id, 'alice', $this->clock()->now());
		self::assertNotNull($revived);
		self::assertSame($job->id, $revived->id);
		self::assertSame(0, $revived->attempts);
		self::assertEquals(JobSubject::account('alice'), $revived->subject);
		self::assertSame(0, $this->queue()->deadLetterCount());
		self::assertSame(1, $this->queue()->pendingCount());

		// The revived job is reservable again right now.
		$reserved = $this->queue()->reserve(10, $this->clock()->now());
		self::assertCount(1, $reserved);
		self::assertSame($job->id, $reserved[0]->id);

		// A second retry of the same id finds nothing: the row is pending.
		self::assertNull($this->queue()->retryDeadLetter($job->id, 'alice', $this->clock()->now()));
		self::assertNull($this->queue()->findDeadLettered($job->id));
	}

	public function testRetryDeadLetterOfAnUnknownIdReturnsNull(): void
	{
		self::assertNull($this->queue()->retryDeadLetter('no-such-job', 'alice', $this->clock()->now()));
	}
}
