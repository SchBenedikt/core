<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpoint;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillState;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function mb_strlen;
use function trim;

/**
 * Schedules and drives resumable remote outbox backfills.
 *
 * `schedule()` is the host entry point — call it when a local account
 * follows a remote actor (or from a maintenance command). It records a
 * durable checkpoint and queues one job; the job payload carries only the
 * actor id, so it stays bounded no matter how large the outbox is.
 *
 * Each queued run advances the checkpoint by at most `maxItems` items and
 * `maxPages` fetches, then either completes the checkpoint or queues its own
 * continuation. A restart, a replayed job or a second `schedule()` call all
 * resume from the stored cursor; imported activities deduplicate on their
 * ids, so overlapping runs cannot store a post twice.
 *
 * `fetch_failed` is the only retryable refusal: it is rethrown so the queue
 * applies its backoff. Every other `RemoteBackfillException` reason is
 * permanent for this run — the checkpoint is marked failed with the stable
 * reason and the job completes, so a poisoned outbox cannot burn attempts.
 * A checkpoint that has already consumed `maxTotalPages` collection pages
 * fails with `page_budget_exceeded`, so a cyclic `next` chain cannot
 * requeue forever.
 */
final class RemoteBackfillScheduler
{
	public const DEFAULT_MAX_ITEMS = 50;

	public const MAX_ITEMS = 200;

	public const DEFAULT_MAX_PAGES = 5;

	public const MAX_PAGES = 10;

	/** Matches the checkpoint column; actor ids are absolute URLs. */
	private const MAX_ACTOR_LENGTH = 512;

	private const MAX_URL_LENGTH = 2048;

	/**
	 * Total collection pages one checkpoint may consume across all batches.
	 * Per-batch limits bound each job, but a cyclic `next` chain could
	 * otherwise requeue forever; the cumulative cap fails the run instead.
	 */
	private const DEFAULT_MAX_TOTAL_PAGES = 500;

	public function __construct(
		private readonly RemoteOutboxBackfill $backfill,
		private readonly RemoteBackfillCheckpointStore $checkpoints,
		private readonly JobQueue $queue,
		private readonly Clock $clock,
		private readonly LoggerInterface $logger = new NullLogger(),
		private readonly int $maxTotalPages = self::DEFAULT_MAX_TOTAL_PAGES,
	) {
		if ($maxTotalPages < 1) {
			throw new InvalidArgumentException('The total page budget must be at least one.');
		}
	}

	/**
	 * Ensures a backfill for the actor is queued.
	 *
	 * A still-running checkpoint keeps its cursor and limits — the new job
	 * resumes where the last batch stopped. A completed or failed checkpoint
	 * is replaced by a fresh run with the given limits, which is also how an
	 * operator retries a backfill after the outbox was fixed.
	 */
	public function schedule(
		string $actorId,
		string $outboxUrl,
		?int $maxItems = null,
		?int $maxPages = null,
	): RemoteBackfillCheckpoint {
		$actorId = trim($actorId);
		$outboxUrl = trim($outboxUrl);

		if ($actorId === '' || mb_strlen($actorId) > self::MAX_ACTOR_LENGTH) {
			throw new InvalidArgumentException('A backfill needs an actor id of at most ' . self::MAX_ACTOR_LENGTH . ' characters.');
		}

		if ($outboxUrl === '' || mb_strlen($outboxUrl) > self::MAX_URL_LENGTH) {
			throw new InvalidArgumentException('A backfill needs an outbox URL of at most ' . self::MAX_URL_LENGTH . ' characters.');
		}

		$maxItems ??= self::DEFAULT_MAX_ITEMS;
		$maxPages ??= self::DEFAULT_MAX_PAGES;
		if ($maxItems < 1 || $maxItems > self::MAX_ITEMS || $maxPages < 1 || $maxPages > self::MAX_PAGES) {
			throw new InvalidArgumentException(
				'Backfill limits must be between 1 and ' . self::MAX_ITEMS . ' items and '
				. self::MAX_PAGES . ' pages per batch.',
			);
		}

		$existing = $this->checkpoints->find($actorId);
		if ($existing !== null && $existing->state === RemoteBackfillState::Running) {
			$this->queue->push(JobType::FEDERATION_OUTBOX_BACKFILL, ['actor_id' => $actorId]);

			return $existing;
		}

		$checkpoint = RemoteBackfillCheckpoint::begin(
			$actorId,
			$outboxUrl,
			$maxItems,
			$maxPages,
			$this->clock->now(),
		);
		$this->checkpoints->save($checkpoint);
		$this->queue->push(JobType::FEDERATION_OUTBOX_BACKFILL, ['actor_id' => $actorId]);

		return $checkpoint;
	}

	/**
	 * Runs one batch for the queued job.
	 *
	 * The checkpoint is the stored state the handler re-verifies before any
	 * network access: a job without a running checkpoint — unscheduled,
	 * already finished or stopped — is a no-op, and a deleted account's
	 * follow edges are re-checked inside the backfill itself.
	 */
	public function run(string $actorId): void
	{
		$checkpoint = $this->checkpoints->find($actorId);
		if ($checkpoint === null || $checkpoint->state !== RemoteBackfillState::Running) {
			return;
		}

		if ($checkpoint->pages >= $this->maxTotalPages) {
			// A `next` chain that never ends (or an outbox too large to be a
			// useful backfill) stops here instead of requeueing forever.
			$this->checkpoints->save($checkpoint->fail('page_budget_exceeded', $this->clock->now()));
			$this->logger->warning('Remote outbox backfill stopped.', [
				'actor_id' => $actorId,
				'reason' => 'page_budget_exceeded',
			]);

			return;
		}

		try {
			$step = $this->backfill->backfillStep(
				$checkpoint->actorId,
				$checkpoint->outboxUrl,
				$checkpoint->cursor,
				$checkpoint->maxItems,
				$checkpoint->maxPages,
			);
		} catch (RemoteBackfillException $exception) {
			if ($exception->reason === 'fetch_failed') {
				// Transient: the queue's backoff decides when to try again.
				throw $exception;
			}

			$this->checkpoints->save($checkpoint->fail($exception->reason, $this->clock->now()));
			$this->logger->warning('Remote outbox backfill stopped.', [
				'actor_id' => $actorId,
				'reason' => $exception->reason,
			]);

			return;
		}

		$this->checkpoints->save($checkpoint->progress(
			$step->cursor,
			$step->pages,
			$step->items,
			$step->stored,
			$step->duplicates,
			$step->skipped,
			$step->done ? RemoteBackfillState::Completed : RemoteBackfillState::Running,
			$this->clock->now(),
		));

		if (!$step->done) {
			$this->queue->push(JobType::FEDERATION_OUTBOX_BACKFILL, ['actor_id' => $actorId]);
		}

		$this->logger->info('Ran a remote outbox backfill batch.', [
			'actor_id' => $actorId,
			'pages' => $step->pages,
			'items' => $step->items,
			'stored' => $step->stored,
			'duplicates' => $step->duplicates,
			'skipped' => $step->skipped,
			'done' => $step->done,
		]);
	}
}
