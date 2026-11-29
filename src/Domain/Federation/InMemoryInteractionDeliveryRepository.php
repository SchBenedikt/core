<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

use function array_slice;
use function max;
use function strcmp;
use function usort;

/**
 * Interaction-delivery storage in memory, for tests and the reference
 * assembly. It keeps the same record-once, dropped-terminal and
 * outcome rules as the SQL adapter.
 */
final class InMemoryInteractionDeliveryRepository implements InteractionDeliveryRepository
{
	/**
	 * @var array<string, InteractionDelivery>
	 */
	private array $deliveries = [];

	public function record(InteractionDelivery $delivery): void
	{
		$this->prune($delivery->createdAt);

		// The first record wins: a replayed enqueue must not reset an outcome
		// the worker already reported.
		$this->deliveries[$delivery->jobId] ??= $delivery;
	}

	public function findByJobId(string $jobId): ?InteractionDelivery
	{
		return $this->deliveries[$jobId] ?? null;
	}

	public function forSubject(string $subjectId, ?InteractionDeliveryState $state, int $limit): array
	{
		$matching = [];
		foreach ($this->deliveries as $delivery) {
			if ($delivery->subjectId !== $subjectId) {
				continue;
			}
			if ($state !== null && $delivery->state !== $state) {
				continue;
			}

			$matching[] = $delivery;
		}

		usort($matching, static function (InteractionDelivery $a, InteractionDelivery $b): int {
			$byUpdated = $b->updatedAt <=> $a->updatedAt;
			if ($byUpdated !== 0) {
				return $byUpdated;
			}

			$byCreated = $b->createdAt <=> $a->createdAt;

			return $byCreated !== 0 ? $byCreated : strcmp($a->jobId, $b->jobId);
		});

		return array_slice($matching, 0, max(1, $limit));
	}

	public function markSending(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		if ($this->isDropped($jobId)) {
			return;
		}

		$this->transition($jobId, InteractionDeliveryState::Sending, $attempts, null, $at);
	}

	public function markDelivered(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null || $delivery->state === InteractionDeliveryState::Dropped) {
			return;
		}

		$this->transition($jobId, InteractionDeliveryState::Delivered, $attempts, null, $at);
	}

	public function markFailing(string $jobId, int $attempts, ?string $error, DateTimeImmutable $at): void
	{
		if ($this->isDropped($jobId)) {
			return;
		}

		$this->transition($jobId, InteractionDeliveryState::Failing, $attempts, $error, $at);
	}

	public function markAbandoned(string $jobId, ?string $error, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null || $delivery->state === InteractionDeliveryState::Dropped) {
			return;
		}

		$this->transition($jobId, InteractionDeliveryState::Abandoned, null, $error, $at);
	}

	public function markDropped(string $jobId, string $reason, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null) {
			return;
		}

		$this->transition($jobId, InteractionDeliveryState::Dropped, null, $reason, $at);
	}

	public function markWaiting(string $jobId, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null || $delivery->state === InteractionDeliveryState::Dropped) {
			return;
		}

		$this->deliveries[$jobId] = new InteractionDelivery(
			jobId: $delivery->jobId,
			subjectId: $delivery->subjectId,
			actorId: $delivery->actorId,
			objectId: $delivery->objectId,
			activityId: $delivery->activityId,
			activityType: $delivery->activityType,
			inbox: $delivery->inbox,
			host: $delivery->host,
			state: InteractionDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $delivery->createdAt,
			updatedAt: $at,
		);
	}

	private function isDropped(string $jobId): bool
	{
		return ($this->deliveries[$jobId] ?? null)?->state === InteractionDeliveryState::Dropped;
	}

	private function transition(
		string $jobId,
		InteractionDeliveryState $state,
		?int $attempts,
		?string $error,
		DateTimeImmutable $at,
	): void {
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null) {
			return;
		}

		$this->deliveries[$jobId] = new InteractionDelivery(
			jobId: $delivery->jobId,
			subjectId: $delivery->subjectId,
			actorId: $delivery->actorId,
			objectId: $delivery->objectId,
			activityId: $delivery->activityId,
			activityType: $delivery->activityType,
			inbox: $delivery->inbox,
			host: $delivery->host,
			state: $state,
			attempts: $attempts ?? $delivery->attempts,
			lastError: $error ?? $delivery->lastError,
			createdAt: $delivery->createdAt,
			updatedAt: $at,
		);
	}

	private function prune(DateTimeImmutable $now): void
	{
		$cutoff = $now->modify('-' . InteractionDeliveryRepository::RETENTION_SECONDS . ' seconds');
		foreach ($this->deliveries as $jobId => $delivery) {
			if ($delivery->updatedAt < $cutoff) {
				unset($this->deliveries[$jobId]);
			}
		}
	}
}
