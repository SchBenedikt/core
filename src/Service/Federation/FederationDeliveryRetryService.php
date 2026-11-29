<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\FollowDeliveryState;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDeliveryRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Service\DeliveryRetryNotAllowedException;
use DateTimeImmutable;

use function is_string;
use function trim;

/**
 * The operator retry path for dead-lettered federation deliveries.
 *
 * A dead-lettered `federation.deliver` job — a post, reply, Like, Undo or
 * Announce that exhausted its retries or hit a terminal refusal — used to
 * be stranded: the queue kept the row but nothing could send it again. This
 * service revives the same job row, so the delivery record keyed by the job
 * id keeps correlating and the activity id stays stable: a peer that
 * received the activity despite the recorded failure deduplicates the
 * retry, and the dispatch-time guards still apply — a superseded reaction
 * or a post deleted since enqueue completes without a request.
 *
 * Authorization is ownership, not role: only the account the delivery
 * belongs to may retry it. Ownership is proven by the job's account
 * subject, falling back to the durable delivery records for rows enqueued
 * before subjects existed. A job whose owner cannot be proven reports the
 * same "not found" as a missing id, so the id alone reveals nothing.
 */
final class FederationDeliveryRetryService
{
	public function __construct(
		private readonly JobQueue $queue,
		private readonly Clock $clock,
		private readonly ?PostDeliveryRepository $postDeliveries = null,
		private readonly ?InteractionDeliveryRepository $interactionDeliveries = null,
		private readonly ?PostRepository $posts = null,
		private readonly ?FollowingRepository $following = null,
	) {
	}

	/**
	 * Revives one dead-lettered delivery job for the account that owns it.
	 *
	 * @return ?Job the revived job, or null when no dead letter has this id,
	 *              the caller does not own it, or the revival lost a race
	 *              with another retry
	 *
	 * @throws DeliveryRetryNotAllowedException when the caller owns the job
	 *         but its logical work is no longer retryable
	 */
	public function retry(string $userId, string $jobId): ?Job
	{
		$userId = trim($userId);
		$jobId = trim($jobId);

		$dead = $this->queue->findDeadLettered($jobId);
		if ($dead === null) {
			return null;
		}

		if ($dead->type !== JobType::FEDERATION_DELIVER && $dead->type !== JobType::FEDERATION_FOLLOW) {
			// Not a delivery at all: report it as absent rather than
			// confirming the job exists.
			return null;
		}

		if (!$this->authorize($userId, $dead)) {
			return null;
		}

		if ($dead->type === JobType::FEDERATION_FOLLOW) {
			$this->authorizeFollow($userId, $dead);
		}

		$now = $this->clock->now();
		$revived = $this->queue->retryDeadLetter($jobId, $userId, $now);
		if ($revived === null) {
			// Another retry or a completion won the row between the read and
			// the update; the caller sees the same "not found" as a missing id.
			return null;
		}

		// The delivery records mirror the queue's own reset so the owner's
		// diagnostics show the job waiting again instead of abandoned.
		$this->postDeliveries?->markWaiting($jobId, $now);
		$this->interactionDeliveries?->markWaiting($jobId, $now);

		if ($dead->type === JobType::FEDERATION_FOLLOW) {
			$this->reopenFollowDelivery($dead, $now);
		}

		return $revived;
	}

	/**
	 * The delivery belongs to the account named by its subject, or — for
	 * rows enqueued before subjects existed — to the author/subject recorded
	 * on the durable delivery row.
	 */
	private function authorize(string $userId, Job $job): bool
	{
		$subject = $job->subject;
		if ($subject?->isAccount() === true) {
			return $subject->id === $userId;
		}

		return $this->ownsRecordedDelivery($userId, $job->id);
	}

	private function ownsRecordedDelivery(string $userId, string $jobId): bool
	{
		$interaction = $this->interactionDeliveries?->findByJobId($jobId);
		if ($interaction !== null) {
			return $interaction->subjectId === $userId;
		}

		$post = $this->postDeliveries?->findByJobId($jobId);
		if ($post !== null && $this->posts !== null) {
			return $this->posts->find($post->postId)?->authorId === $userId;
		}

		return false;
	}

	/**
	 * A Follow job may only be revived while its edge still qualifies: a
	 * pending edge whose transport gave up, exactly the rule the follow
	 * retry route applies. An Undo job has no row by design and stays
	 * retryable — it is idempotent at the peer.
	 */
	private function authorizeFollow(string $userId, Job $job): void
	{
		$operation = $job->payload['operation'] ?? null;
		$followId = $job->payload['follow_id'] ?? null;

		if (!is_string($operation) || !is_string($followId) || trim($followId) === '') {
			throw new DeliveryRetryNotAllowedException(
				'This follow delivery payload is incomplete.',
			);
		}

		if ($operation === 'undo') {
			return;
		}

		if ($operation !== 'follow' || $this->following === null) {
			throw new DeliveryRetryNotAllowedException(
				'This follow delivery cannot be retried.',
			);
		}

		$followed = $this->following->findById(trim($followId));
		if ($followed === null || $followed->localUserId !== $userId) {
			throw new DeliveryRetryNotAllowedException(
				'The followed actor no longer exists for this account.',
			);
		}

		$delivery = $followed->delivery;
		$retryable = $followed->state === FollowState::Pending
			&& ($delivery === null || $delivery->state === FollowDeliveryState::Abandoned);
		if (!$retryable) {
			throw new DeliveryRetryNotAllowedException(
				'This follow cannot be retried in its current state.',
			);
		}
	}

	/**
	 * Mirrors {@see \AlohaSocial\Core\Service\FollowingService::retryFollow()}:
	 * the revived job opens a new delivery cycle so the worker's first
	 * observation reports on top of the waiting state.
	 */
	private function reopenFollowDelivery(Job $job, DateTimeImmutable $now): void
	{
		if ($this->following === null) {
			return;
		}

		$operation = $job->payload['operation'] ?? null;
		$followId = $job->payload['follow_id'] ?? null;
		if ($operation !== 'follow' || !is_string($followId)) {
			return;
		}

		$this->following->updateDelivery(
			trim($followId),
			FollowDeliveryState::Waiting,
			0,
			null,
			$now,
		);
	}
}
