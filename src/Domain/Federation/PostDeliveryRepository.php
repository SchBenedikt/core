<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

/**
 * Durable record of where each delivery of a local post got to.
 *
 * The job queue deletes a row the moment it completes, so without this store
 * "delivered" is indistinguishable from "never queued". Rows are written when
 * the delivery is enqueued and advanced by the worker's lifecycle observer;
 * they are the only delivery diagnostics a post's author may read, which is
 * why they carry the inbox host and the sanitized failure reason but never
 * the activity payload.
 *
 * Retention matches the reference behaviour: a row stops mattering after
 * {@see self::RETENTION_SECONDS}, enforced at read time by callers and
 * enforced physically on every {@see self::record()} call, which deletes
 * expired rows before inserting the new one.
 */
interface PostDeliveryRepository
{
	/** How long a delivery row stays meaningful to its author. */
	public const RETENTION_SECONDS = 604_800;

	/**
	 * Stores a freshly queued delivery. Recording the same job id twice is a
	 * no-op; the first state wins because a replayed enqueue must not reset
	 * an outcome the worker already reported.
	 */
	public function record(PostDelivery $delivery): void;

	/**
	 * The stored delivery of one job, or null when the job was never a
	 * recorded post delivery (other job types share the queue).
	 */
	public function findByJobId(string $jobId): ?PostDelivery;

	/**
	 * Every recorded delivery of one post, in queue order.
	 *
	 * @return list<PostDelivery>
	 */
	public function forPost(string $postId): array;

	/**
	 * The worker reserved the job: the attempt is in flight. `attempts` is
	 * the number of the attempt now running, so a first try reports 1.
	 */
	public function markSending(string $jobId, int $attempts, DateTimeImmutable $at): void;

	/**
	 * The handler completed: the peer answered 2xx. `attempts` counts the
	 * tries it took, including the one that just succeeded.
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
	 * An operator retried the dead-lettered job: the delivery waits for its
	 * next attempt again and the attempt counter restarts, matching the
	 * queue's own reset.
	 */
	public function markWaiting(string $jobId, DateTimeImmutable $at): void;
}
