<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use AlohaSocial\Core\Domain\Account\AccountDeletionSweeper;
use AlohaSocial\Core\Domain\Account\AccountWriteGuard;
use AlohaSocial\Core\Platform\Clock\Clock;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Runs due jobs.
 *
 * One job that fails never stops the batch. The worker separates the two
 * failures that used to share one catch block:
 *
 * - the handler failed, so the queue retries with backoff (or dead-letters a
 *   terminal payload/type error immediately);
 * - the handler succeeded but removing the reservation failed, so the handler
 *   is not run again and the job is not marked failed. The durable queue's
 *   reservation TTL recovers it if this process dies.
 */
final class JobWorker
{
	public function __construct(
		private readonly JobQueue $queue,
		private readonly JobHandlerRegistry $handlers,
		private readonly Clock $clock,
		private readonly LoggerInterface $logger = new NullLogger(),
		private readonly ?AccountWriteGuard $accountWriteGuard = null,
		private readonly ?AccountDeletionSweeper $accountDeletionSweeper = null,
		private readonly ?JobLifecycleObserver $observer = null,
		private readonly int $leaseRenewAfterSeconds = LeaseRenewableJobQueue::RENEW_AFTER_SECONDS,
	) {
	}

	/**
	 * @return int how many jobs were handled, successfully or not
	 */
	public function runOnce(int $limit = 10): int
	{
		$reserved = $this->queue->reserve($limit, $this->clock->now());
		$handled = 0;

		foreach ($reserved as $job) {
			$handled++;
			$this->observe('reserved', $job);

			// A long-running earlier job can leave a later job in this
			// batch waiting past the renew threshold. Renew its lease
			// before handling it; a queue that cannot renew never changes
			// behaviour here.
			if ($this->queue instanceof LeaseRenewableJobQueue && $job->reservedAt !== null) {
				$now = $this->clock->now();
				$age = $now->getTimestamp() - $job->reservedAt->getTimestamp();

				if ($age >= $this->leaseRenewAfterSeconds) {
					$renewed = null;
					$renewFailed = false;
					try {
						$renewed = $this->queue->renew($job, $now);
					} catch (Throwable $exception) {
						$renewFailed = true;
						$this->logger->warning(
							'Job {id} of type {type} could not renew its lease with {code}: {message}',
							[
								'id' => $job->id,
								'type' => $job->type,
								'code' => JobFailureCode::LEASE_LOST,
								'message' => $exception->getMessage(),
								'exception' => $exception,
							],
						);
					}

					if ($renewed === null) {
						// The lease was lost (or could not be renewed):
						// another worker owns the reservation now, so
						// handling, completing, failing or dead-lettering
						// it here would corrupt the new owner's work.
						// Leave the foreign reservation intact.
						if (!$renewFailed) {
							$this->logger->warning(
								'Job {id} of type {type} lost its lease before handling with {code}: another worker owns the reservation',
								[
									'id' => $job->id,
									'type' => $job->type,
									'code' => JobFailureCode::LEASE_LOST,
								],
							);
						}

						$this->observe('abandoned', $job);

						continue;
					}

					$job = $renewed;
				}
			}

			if ($this->isBlockedByAccountDeletion($job)) {
				$this->observe('abandoned', $job);
				try {
					$this->queue->complete($job);
				} catch (Throwable $exception) {
					$this->logger->error(
						'Job {id} of type {type} was cancelled by an account deletion but could not be removed: {message}',
						[
							'id' => $job->id,
							'type' => $job->type,
							'message' => $exception->getMessage(),
							'exception' => $exception,
						],
					);
				}

				continue;
			}

			// Cooperative heartbeat for handlers that run long loops:
			// renews this reservation once the renewal threshold passes
			// and reports ownership loss. The renewed copy replaces
			// $job (by reference) so completion/failure stay fenced to
			// the current reservation; a lost lease marks the outcome
			// abandonment below instead of touching the foreign record.
			$leaseLost = false;
			$heartbeat = null;
			if ($this->queue instanceof LeaseRenewableJobQueue && $job->reservedAt !== null) {
				$renewableQueue = $this->queue;
				$heartbeat = function () use (&$job, &$leaseLost, $renewableQueue): bool {
					if ($leaseLost) {
						return false;
					}
					$now = $this->clock->now();
					$reservedAt = $job->reservedAt;
					if ($reservedAt === null || $now->getTimestamp() - $reservedAt->getTimestamp() < $this->leaseRenewAfterSeconds) {
						return true;
					}
					try {
						$renewed = $renewableQueue->renew($job, $now);
					} catch (Throwable $exception) {
						$leaseLost = true;
						$this->logger->warning(
							'Job {id} of type {type} could not renew its lease during handling with {code}: {message}',
							[
								'id' => $job->id,
								'type' => $job->type,
								'code' => JobFailureCode::LEASE_LOST,
								'message' => $exception->getMessage(),
								'exception' => $exception,
							],
						);

						return false;
					}
					if ($renewed === null) {
						$leaseLost = true;
						$this->logger->warning(
							'Job {id} of type {type} lost its lease during handling with {code}: another worker owns the reservation',
							[
								'id' => $job->id,
								'type' => $job->type,
								'code' => JobFailureCode::LEASE_LOST,
							],
						);

						return false;
					}
					$job = $renewed;

					return true;
				};
			}

			try {
				$this->handlers->handle($job, $heartbeat);
			} catch (TerminalJobException $exception) {
				$this->logger->warning(
					'Job {id} of type {type} stopped with terminal error {code}: {message}',
					[
						'id' => $job->id,
						'type' => $job->type,
						'code' => $exception->errorCode(),
						'message' => $exception->getMessage(),
						'attempt' => $job->attempts + 1,
						'terminal' => true,
						'exception' => $exception,
					],
				);

				$this->sweepIfBlocked($job);
				$this->observe('abandoned', $job);
				if ($leaseLost) {
					continue;
				}
				try {
					$this->queue->deadLetter($job, $exception, $this->clock->now());
				} catch (Throwable $queueException) {
					// Dead-lettering is bookkeeping: a queue failure here
					// must not abort the rest of the batch. The
					// reservation TTL recovers the row if this process
					// dies before recording it.
					$this->logger->error(
						'Job {id} of type {type} stopped terminally but could not be dead-lettered with {code}: {message}',
						[
							'id' => $job->id,
							'type' => $job->type,
							'code' => JobFailureCode::OUTCOME_RECORD_FAILED,
							'message' => $queueException->getMessage(),
							'exception' => $queueException,
						],
					);
				}

				continue;
			} catch (Throwable $exception) {
				$this->logger->warning(
					'Job {id} of type {type} failed with {code}: {message}',
					[
						'id' => $job->id,
						'type' => $job->type,
						'code' => JobFailureCode::HANDLER_FAILED,
						'message' => $exception->getMessage(),
						'attempt' => $job->attempts + 1,
						'terminal' => false,
						'exception' => $exception,
					],
				);

				$this->sweepIfBlocked($job);
				if ($leaseLost) {
					$this->observe('abandoned', $job);

					continue;
				}
				$this->observe('failed', $job, $exception);
				try {
					$this->queue->fail($job, $exception, $this->clock->now());
				} catch (Throwable $queueException) {
					// Recording the failure is bookkeeping: a queue
					// failure here must not abort the rest of the batch.
					// The reservation TTL recovers the row instead.
					$this->logger->error(
						'Job {id} of type {type} failed but the failure could not be recorded with {code}: {message}',
						[
							'id' => $job->id,
							'type' => $job->type,
							'code' => JobFailureCode::OUTCOME_RECORD_FAILED,
							'message' => $queueException->getMessage(),
							'exception' => $queueException,
						],
					);
				}

				continue;
			}

			if ($leaseLost) {
				$this->observe('abandoned', $job);

				continue;
			}

			$this->sweepIfBlocked($job);
			$this->observe('completed', $job);

			try {
				$this->queue->complete($job);
			} catch (Throwable $exception) {
				// The side effect already happened. Calling fail() here would
				// make the queue run the handler again, duplicating whatever it
				// wrote. Leave the reservation for the TTL-based recovery and
				// make the lost completion visible.
				$this->logger->error(
					'Job {id} of type {type} completed but could not be removed with {code}: {message}',
					[
						'id' => $job->id,
						'type' => $job->type,
						'code' => JobFailureCode::COMPLETION_FAILED,
						'message' => $exception->getMessage(),
						'exception' => $exception,
					],
				);
			}
		}

		return $handled;
	}

	/**
	 * Reports one lifecycle point to the observer. An observer is a
	 * diagnostic side channel: its failure is logged and swallowed so it can
	 * never change the job's outcome.
	 */
	private function observe(string $point, Job $job, ?Throwable $error = null): void
	{
		if ($this->observer === null) {
			return;
		}

		try {
			match ($point) {
				'reserved' => $this->observer->reserved($job),
				'completed' => $this->observer->completed($job),
				'failed' => $this->observer->failed($job, $error ?? new \RuntimeException('unknown')),
				default => $this->observer->abandoned($job),
			};
		} catch (Throwable $exception) {
			$this->logger->error(
				'Job lifecycle observer failed for job {id}: {message}',
				['id' => $job->id, 'message' => $exception->getMessage(), 'exception' => $exception],
			);
		}
	}

	private function isBlockedByAccountDeletion(Job $job): bool
	{
		if (!$job->subject?->isAccount() || $this->accountWriteGuard === null) {
			return false;
		}

		return $this->accountWriteGuard->accountWriteStatus($job->subject->id) !== null;
	}

	private function sweepIfBlocked(Job $job): void
	{
		if ($this->accountDeletionSweeper === null || !$this->isBlockedByAccountDeletion($job)) {
			return;
		}

		try {
			$this->accountDeletionSweeper->sweep($job->subject->id);
		} catch (Throwable $exception) {
			$this->logger->error(
				'Job {id} of type {type} completed for a deleted account, but its late writes could not be swept: {message}',
				[
					'id' => $job->id,
					'type' => $job->type,
					'message' => $exception->getMessage(),
					'exception' => $exception,
				],
			);
		}
	}
}
