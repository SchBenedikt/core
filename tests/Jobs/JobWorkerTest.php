<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Jobs;

use AlohaSocial\Core\Domain\Account\AccountDeletionSweeper;
use AlohaSocial\Core\Domain\Account\AccountWriteGuard;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\HeartbeatJobHandler;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobFailureCode;
use AlohaSocial\Core\Jobs\JobHandler;
use AlohaSocial\Core\Jobs\JobHandlerRegistry;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobWorker;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\ArrayPsrLogger;
use AlohaSocial\Core\Tests\Support\CompletionFailingJobQueue;
use AlohaSocial\Core\Tests\Support\FailingJobHandler;
use AlohaSocial\Core\Tests\Support\OutcomeFailingJobQueue;
use AlohaSocial\Core\Tests\Support\RecordingJobHandler;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PDO;
use PHPUnit\Framework\TestCase;

final class MutableAccountWriteGuard implements AccountWriteGuard
{
	public ?int $status = null;

	public function accountWriteStatus(string $userId): ?int
	{
		return $this->status;
	}
}

final class JobWorkerTest extends TestCase
{
	private FrozenClock $clock;

	private InMemoryJobQueue $queue;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->queue = new InMemoryJobQueue($this->clock, new SequenceIdGenerator('job-'));
	}

	public function testHandlesAPendingJob(): void
	{
		$handler = new RecordingJobHandler();
		$this->queue->push('test', ['n' => 1]);

		$handled = $this->worker($handler)->runOnce();

		self::assertSame(1, $handled);
		self::assertCount(1, $handler->jobs);
		self::assertSame(['n' => 1], $handler->jobs[0]->payload);
		self::assertSame(0, $this->queue->pendingCount());
	}

	public function testAJobForAnErasedAccountNeverReachesItsHandler(): void
	{
		$handler = new RecordingJobHandler();
		$this->queue->push('test', [], null, JobSubject::account('alice'));
		$guard = new class implements AccountWriteGuard {
			public function accountWriteStatus(string $userId): ?int
			{
				return $userId === 'alice' ? 410 : null;
			}
		};

		$worker = new JobWorker(
			$this->queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			new ArrayPsrLogger(),
			$guard,
		);

		self::assertSame(1, $worker->runOnce());
		self::assertCount(0, $handler->jobs);
		self::assertSame(0, $this->queue->pendingCount());
		self::assertSame(0, $this->queue->deadLetterCount());
	}

	public function testAJobThatFreezesDuringItsHandlerIsSwept(): void
	{
		$guard = new MutableAccountWriteGuard();
		$sweeper = new class implements AccountDeletionSweeper {
			/** @var list<string> */
			public array $swept = [];

			public function sweep(string $userId): void
			{
				$this->swept[] = $userId;
			}
		};
		$handler = new class($guard) implements JobHandler {
			public function __construct(private readonly MutableAccountWriteGuard $guard)
			{
			}

			public function handle(Job $job): void
			{
				// Simulate a handler that committed after the account was frozen.
				$this->guard->status = 410;
			}
		};
		$this->queue->push('test', [], null, JobSubject::account('alice'));
		$worker = new JobWorker(
			$this->queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			new ArrayPsrLogger(),
			$guard,
			$sweeper,
		);

		$worker->runOnce();

		self::assertSame(['alice'], $sweeper->swept);
		self::assertSame(0, $this->queue->pendingCount());
	}

	public function testRespectsTheBatchLimit(): void
	{
		$handler = new RecordingJobHandler();
		$this->queue->push('test', []);
		$this->queue->push('test', []);
		$this->queue->push('test', []);

		$handled = $this->worker($handler)->runOnce(2);

		self::assertSame(2, $handled);
		self::assertCount(2, $handler->jobs);
		self::assertSame(1, $this->queue->pendingCount());
	}

	public function testDoesNotRunAJobThatIsNotDueYet(): void
	{
		$handler = new RecordingJobHandler();
		$this->queue->push('test', [], Time::parse('2026-11-11T10:05:00Z'));

		self::assertSame(0, $this->worker($handler)->runOnce());
		self::assertSame([], $handler->jobs);
	}

	public function testAFailingJobIsRetriedAndLogged(): void
	{
		$handler = new FailingJobHandler();
		$logger = new ArrayPsrLogger();
		$this->queue->push('test', []);

		self::assertSame(1, $this->worker($handler, $logger)->runOnce());

		self::assertSame(1, $this->queue->pendingCount());
		self::assertSame(0, $this->queue->deadLetterCount());
		self::assertSame(['warning'], $logger->levels());
		self::assertStringContainsString('failed', $logger->records[0]['message']);
		self::assertSame(JobFailureCode::HANDLER_FAILED, $logger->records[0]['context']['code']);
	}

	public function testARetriedJobRunsAgainAfterTheBackoff(): void
	{
		$handler = new FailingJobHandler();
		$this->queue->push('test', []);

		$this->worker($handler)->runOnce();

		$this->clock->advance(InMemoryJobQueue::BASE_BACKOFF_SECONDS);
		$this->worker($handler)->runOnce();

		self::assertSame(2, $handler->attempts);
	}

	public function testAJobThatKeepsFailingIsDeadLettered(): void
	{
		$handler = new FailingJobHandler();
		$this->queue->push('test', []);
		$this->worker($handler)->runOnce();

		for ($attempt = 1; $attempt < InMemoryJobQueue::MAX_ATTEMPTS; $attempt++) {
			$this->clock->advance(InMemoryJobQueue::MAX_BACKOFF_SECONDS);
			$this->worker($handler)->runOnce();
		}

		self::assertSame(0, $this->queue->pendingCount());
		self::assertSame(1, $this->queue->deadLetterCount());
		self::assertSame(InMemoryJobQueue::MAX_ATTEMPTS, $handler->attempts);
	}

	public function testAnUnknownJobTypeEndsInTheDeadLettersImmediately(): void
	{
		$this->queue->push('nobody-handles-this', []);
		$worker = new JobWorker($this->queue, new JobHandlerRegistry(), $this->clock);

		$worker->runOnce();

		self::assertSame(0, $this->queue->pendingCount());
		self::assertSame(1, $this->queue->deadLetterCount());
	}

	public function testATerminalPayloadFailureIsDeadLetteredImmediately(): void
	{
		$handler = new class implements JobHandler {
			public int $attempts = 0;

			public function handle(Job $job): void
			{
				$this->attempts++;

				throw new InvalidJobPayloadException('The stored payload is invalid.');
			}
		};
		$logger = new ArrayPsrLogger();
		$this->queue->push('test', []);
		$worker = new JobWorker(
			$this->queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			$logger,
		);

		$worker->runOnce();

		self::assertSame(1, $handler->attempts);
		self::assertSame(0, $this->queue->pendingCount());
		self::assertSame(1, $this->queue->deadLetterCount());
		self::assertSame(JobFailureCode::INVALID_PAYLOAD, $logger->records[0]['context']['code']);
		self::assertTrue($logger->records[0]['context']['terminal']);
	}

	public function testACompletionFailureDoesNotFailOrRerunTheHandler(): void
	{
		$job = new Job('job-1', 'test', [], $this->clock->now());
		$queue = new CompletionFailingJobQueue($job);
		$handler = new RecordingJobHandler();
		$logger = new ArrayPsrLogger();
		$worker = new JobWorker(
			$queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			$logger,
		);

		$worker->runOnce();

		self::assertCount(1, $handler->jobs);
		self::assertSame(0, $queue->failCalls);
		self::assertSame(0, $queue->deadLetterCalls);
		self::assertSame(['error'], $logger->levels());
		self::assertSame(JobFailureCode::COMPLETION_FAILED, $logger->records[0]['context']['code']);
	}

	public function testWorkerRenewsAStaleBatchWaiterBeforeHandlingIt(): void
	{
		$handler = new class($this->clock) implements JobHandler {
			/** @var list<Job> */
			public array $jobs = [];

			public function __construct(private readonly FrozenClock $clock)
			{
			}

			public function handle(Job $job): void
			{
				$this->jobs[] = $job;

				if (($job->payload['n'] ?? null) === 1) {
					$this->clock->advance(200);
				}
			}
		};
		$this->queue->push('test', ['n' => 1]);
		$this->queue->push('test', ['n' => 2]);

		$handled = $this->worker($handler)->runOnce();

		self::assertSame(2, $handled);
		self::assertCount(2, $handler->jobs);
		self::assertSame(2, $handler->jobs[1]->payload['n']);
		self::assertNotNull($handler->jobs[1]->reservedAt);
		self::assertSame(
			Time::format(Time::parse('2026-11-11T10:00:00Z')->modify('+200 seconds')),
			Time::format($handler->jobs[1]->reservedAt),
		);
		self::assertSame(0, $this->queue->pendingCount());
	}

	public function testWorkerDoesNotHandleOrCompleteAJobWhoseLeaseWasStolen(): void
	{
		$databasePath = sys_get_temp_dir() . '/alohasocial-worker-lease-' . bin2hex(random_bytes(8)) . '.sqlite';

		try {
			$connection = static fn (): PdoConnection => new PdoConnection(new PDO('sqlite:' . $databasePath));
			JobSchema::create($connection());

			$queueA = new PdoJobQueue($connection(), $this->clock, new SequenceIdGenerator('job-'));
			$queueB = new PdoJobQueue($connection(), $this->clock, new RandomIdGenerator());
			$queueA->push('test', ['role' => 'trigger']);
			$victim = $queueA->push('test', ['role' => 'victim']);

			$handler = new class($this->clock, $queueB) implements JobHandler {
				/** @var list<Job> */
				public array $jobs = [];

				public ?Job $stolenVictim = null;

				public function __construct(
					private readonly FrozenClock $clock,
					private readonly PdoJobQueue $otherQueue,
				) {
				}

				public function handle(Job $job): void
				{
					$this->jobs[] = $job;

					if (count($this->jobs) === 1) {
						// A long first job: by the time it finishes, every
						// reservation in the batch is past the TTL, so a
						// second worker reclaims them — including the
						// waiting victim. Capture the victim's stolen copy
						// to prove the first worker left it intact.
						$this->clock->advance(400);
						foreach ($this->otherQueue->reserve(10, $this->clock->now()) as $stolen) {
							if ($stolen->id !== $job->id) {
								$this->stolenVictim = $stolen;
							}
						}
					}
				}
			};

			$logger = new ArrayPsrLogger();
			$worker = new JobWorker(
				$queueA,
				(new JobHandlerRegistry())->with('test', $handler),
				$this->clock,
				$logger,
			);

			$handled = $worker->runOnce(10);

			self::assertSame(2, $handled);
			self::assertCount(1, $handler->jobs);
			self::assertNotNull($handler->stolenVictim);
			self::assertSame($victim->id, $handler->stolenVictim->id);
			self::assertContains('warning', $logger->levels());

			// The victim row was neither handled nor completed/deleted by
			// the first worker: it is still there, reserved by the second.
			$rowCount = (int) $connection()->fetchValue(
				'SELECT COUNT(*) FROM ' . JobSchema::TABLE . ' WHERE id = :id',
				['id' => $victim->id],
			);
			self::assertSame(1, $rowCount);
			self::assertSame(0, $queueB->deadLetterCount());

			// And the stolen copy is the one that can complete it.
			$queueB->complete($handler->stolenVictim);
			$rowCountAfter = (int) $connection()->fetchValue(
				'SELECT COUNT(*) FROM ' . JobSchema::TABLE . ' WHERE id = :id',
				['id' => $victim->id],
			);
			self::assertSame(0, $rowCountAfter);
		} finally {
			@unlink($databasePath);
		}
	}

	public function testHeartbeatRenewsTheLeaseDuringALongHandler(): void
	{
		$handler = new class($this->queue, $this->clock) implements HeartbeatJobHandler {
			public ?bool $reclaimableMidway = null;

			/** @var list<bool> */
			public array $heartbeatResults = [];

			public function __construct(
				private readonly InMemoryJobQueue $queue,
				private readonly FrozenClock $clock,
			) {
			}

			public function handle(Job $job): void
			{
				$this->handleWithHeartbeat($job, static fn (): bool => true);
			}

			public function handleWithHeartbeat(Job $job, callable $heartbeat): void
			{
				// ~240s of work in two stretches, past the 10s renewal
				// threshold both times but inside the reservation TTL
				// counted from the last renewal.
				$this->clock->advance(120);
				$this->heartbeatResults[] = $heartbeat();
				$this->clock->advance(120);
				$this->heartbeatResults[] = $heartbeat();

				// 299s after the last renewal the reservation must not
				// be reclaimable yet; without heartbeats it would be
				// 539s old and handed straight out.
				$this->reclaimableMidway = $this->queue->reserve(
					10,
					$this->clock->now()->modify('+299 seconds'),
				) !== [];
			}
		};
		$this->queue->push('test', []);
		$worker = new JobWorker(
			$this->queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			new ArrayPsrLogger(),
			null,
			null,
			null,
			10,
		);

		self::assertSame(1, $worker->runOnce());
		self::assertSame([true, true], $handler->heartbeatResults);
		self::assertFalse($handler->reclaimableMidway);
		self::assertSame(0, $this->queue->pendingCount());
		self::assertSame(0, $this->queue->deadLetterCount());
	}

	public function testWorkerAbandonsTheJobWhenHeartbeatLosesTheLease(): void
	{
		$handler = new class($this->queue, $this->clock) implements HeartbeatJobHandler {
			public ?bool $heartbeatResult = null;

			public int $stolenCount = 0;

			public function __construct(
				private readonly InMemoryJobQueue $queue,
				private readonly FrozenClock $clock,
			) {
			}

			public function handle(Job $job): void
			{
				$this->handleWithHeartbeat($job, static fn (): bool => true);
			}

			public function handleWithHeartbeat(Job $job, callable $heartbeat): void
			{
				// Another worker reclaims the job after the TTL and
				// completes it while this handler is still running.
				$this->clock->advance(400);
				$stolen = $this->queue->reserve(10, $this->clock->now());
				$this->stolenCount = count($stolen);
				$this->queue->complete($stolen[0]);

				$this->heartbeatResult = $heartbeat();
			}
		};
		$this->queue->push('test', []);
		$worker = new JobWorker(
			$this->queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			new ArrayPsrLogger(),
			null,
			null,
			null,
			10,
		);

		self::assertSame(1, $worker->runOnce());
		self::assertSame(1, $handler->stolenCount, 'the other worker really did reclaim the job');
		self::assertFalse($handler->heartbeatResult, 'heartbeat reports the lost lease');
		// Completed exactly once (by the other worker): the losing
		// worker neither completed, failed nor dead-lettered it again.
		self::assertSame(0, $this->queue->pendingCount());
		self::assertSame(0, $this->queue->deadLetterCount());
		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));
	}

	public function testQueueFailFailureDoesNotStopTheBatch(): void
	{
		$queue = new OutcomeFailingJobQueue($this->queue);
		$queue->throwOnFail = true;
		$logger = new ArrayPsrLogger();
		$queue->push('test', ['n' => 1]);
		$queue->push('test', ['n' => 2]);
		$worker = new JobWorker(
			$queue,
			(new JobHandlerRegistry())->with('test', new FailingJobHandler()),
			$this->clock,
			$logger,
		);

		self::assertSame(2, $worker->runOnce(), 'both jobs attempted despite queue fail() throwing');

		$codes = array_map(static fn (array $record): mixed => $record['context']['code'] ?? null, $logger->records);
		self::assertContains(JobFailureCode::OUTCOME_RECORD_FAILED, $codes);
	}

	public function testQueueDeadLetterFailureDoesNotStopTheBatch(): void
	{
		$queue = new OutcomeFailingJobQueue($this->queue);
		$queue->throwOnDeadLetter = true;
		$logger = new ArrayPsrLogger();
		$handler = new class implements JobHandler {
			public function handle(Job $job): void
			{
				throw new class extends \RuntimeException implements \AlohaSocial\Core\Jobs\TerminalJobException {
					public function errorCode(): string
					{
						return 'test_terminal';
					}
				};
			}
		};
		$queue->push('test', ['n' => 1]);
		$queue->push('test', ['n' => 2]);
		$worker = new JobWorker(
			$queue,
			(new JobHandlerRegistry())->with('test', $handler),
			$this->clock,
			$logger,
		);

		self::assertSame(2, $worker->runOnce(), 'both jobs attempted despite queue deadLetter() throwing');

		$codes = array_map(static fn (array $record): mixed => $record['context']['code'] ?? null, $logger->records);
		self::assertContains(JobFailureCode::OUTCOME_RECORD_FAILED, $codes);
	}

	private function worker(JobHandler $handler, ?ArrayPsrLogger $logger = null): JobWorker
	{
		$registry = (new JobHandlerRegistry())->with('test', $handler);

		return new JobWorker($this->queue, $registry, $this->clock, $logger ?? new ArrayPsrLogger());
	}
}
