<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

/**
 * Durable record of where each delivery of an outbound interaction got to.
 *
 * The job queue deletes a row the moment it completes, so without this store
 * "delivered" is indistinguishable from "never queued" — and a dead-lettered
 * interaction delivery would be invisible to its owner. Rows are written
 * when the delivery is enqueued and advanced by the worker's lifecycle
 * observer.
 *
 * Retention matches {@see PostDeliveryRepository}: a row stops mattering
 * after {@see self::RETENTION_SECONDS}, enforced physically on every
 * {@see self::record()} call.
 */
interface InteractionDeliveryRepository
{
	/** How long a delivery row stays meaningful to its owner. */
	public const RETENTION_SECONDS = PostDeliveryRepository::RETENTION_SECONDS;

	/**
	 * Stores a freshly queued delivery. Recording the same job id twice is a
	 * no-op; the first state wins because a replayed enqueue must not reset
	 * an outcome the worker already reported.
	 */
	public function record(InteractionDelivery $delivery): void;

	/**
	 * The stored delivery of one job, or null when the job was never a
	 * recorded interaction delivery.
	 */
	public function findByJobId(string $jobId): ?InteractionDelivery;

	/**
	 * The recorded deliveries of one account, most recently touched first.
	 *
	 * This is the diagnostics read: an owner reviews where their outbound
	 * interactions got to without seeing another account's rows. `state`
	 * narrows the page to one outcome; `limit` bounds it because the store
	 * is retention-pruned rather than paged.
	 *
	 * @return list<InteractionDelivery>
	 */
	public function forSubject(string $subjectId, ?InteractionDeliveryState $state, int $limit): array;

	/**
	 * The worker reserved the job: the attempt is in flight. `attempts` is
	 * the number of the attempt now running, so a first try reports 1.
	 */
	public function markSending(string $jobId, int $attempts, DateTimeImmutable $at): void;

	/**
	 * The handler completed: the peer answered 2xx. `attempts` counts the
	 * tries it took, including the one that just succeeded.
	 *
	 * A no-op on a `dropped` row: the dispatch-time policy check already
	 * recorded the deliberate outcome, and the worker's completion event
	 * must not relabel it as delivered.
	 */
	public function markDelivered(string $jobId, int $attempts, DateTimeImmutable $at): void;

	/**
	 * The attempt failed and the queue will retry it.
	 */
	public function markFailing(string $jobId, int $attempts, ?string $error, DateTimeImmutable $at): void;

	/**
	 * The job will not run again: terminal error or account cancellation.
	 */
	public function markAbandoned(string $jobId, ?string $error, DateTimeImmutable $at): void;

	/**
	 * Dispatch-time policy refused the delivery: the account's block or
	 * mute edge changed after the job was queued. Terminal and deliberate;
	 * `reason` is the stable policy code, never a response body.
	 */
	public function markDropped(string $jobId, string $reason, DateTimeImmutable $at): void;

	/**
	 * An operator retried the dead-lettered job: the delivery waits for its
	 * next attempt again. `attempts` restarts because the queue restarted
	 * its own counter on the same job.
	 */
	public function markWaiting(string $jobId, DateTimeImmutable $at): void;
}
