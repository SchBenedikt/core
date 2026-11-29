<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

use function usort;

/**
 * Delivery storage in memory, for tests and the reference assembly.
 *
 * It keeps the same record-once and outcome rules as the SQL adapter; the
 * shared contract test is what keeps the two interchangeable.
 */
final class InMemoryPostDeliveryRepository implements PostDeliveryRepository
{
	/**
	 * @var array<string, PostDelivery>
	 */
	private array $deliveries = [];

	public function record(PostDelivery $delivery): void
	{
		$this->prune($delivery->createdAt);

		// The first record wins: a replayed enqueue must not reset an outcome
		// the worker already reported.
		$this->deliveries[$delivery->jobId] ??= $delivery;
	}

	public function findByJobId(string $jobId): ?PostDelivery
	{
		return $this->deliveries[$jobId] ?? null;
	}

	public function forPost(string $postId): array
	{
		$rows = [];
		foreach ($this->deliveries as $delivery) {
			if ($delivery->postId === $postId) {
				$rows[] = $delivery;
			}
		}

		usort($rows, static fn (PostDelivery $a, PostDelivery $b): int => $a->createdAt <=> $b->createdAt);

		return $rows;
	}

	public function markSending(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$this->transition($jobId, PostDeliveryState::Sending, $attempts, $at);
	}

	public function markDelivered(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$this->transition($jobId, PostDeliveryState::Delivered, $attempts, $at);
	}

	public function markFailing(string $jobId, int $attempts, ?string $error, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null) {
			return;
		}

		$this->deliveries[$jobId] = new PostDelivery(
			jobId: $delivery->jobId,
			postId: $delivery->postId,
			inbox: $delivery->inbox,
			host: $delivery->host,
			state: PostDeliveryState::Failing,
			attempts: $attempts,
			lastError: $error ?? $delivery->lastError,
			createdAt: $delivery->createdAt,
			updatedAt: $at,
		);
	}

	public function markAbandoned(string $jobId, ?string $error, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null) {
			return;
		}

		$this->deliveries[$jobId] = new PostDelivery(
			jobId: $delivery->jobId,
			postId: $delivery->postId,
			inbox: $delivery->inbox,
			host: $delivery->host,
			state: PostDeliveryState::Abandoned,
			attempts: $delivery->attempts,
			lastError: $error ?? $delivery->lastError,
			createdAt: $delivery->createdAt,
			updatedAt: $at,
		);
	}

	public function markWaiting(string $jobId, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null) {
			return;
		}

		$this->deliveries[$jobId] = new PostDelivery(
			jobId: $delivery->jobId,
			postId: $delivery->postId,
			inbox: $delivery->inbox,
			host: $delivery->host,
			state: PostDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $delivery->createdAt,
			updatedAt: $at,
		);
	}

	private function transition(string $jobId, PostDeliveryState $state, int $attempts, DateTimeImmutable $at): void
	{
		$delivery = $this->deliveries[$jobId] ?? null;
		if ($delivery === null) {
			return;
		}

		$this->deliveries[$jobId] = new PostDelivery(
			jobId: $delivery->jobId,
			postId: $delivery->postId,
			inbox: $delivery->inbox,
			host: $delivery->host,
			state: $state,
			attempts: $attempts,
			lastError: $delivery->lastError,
			createdAt: $delivery->createdAt,
			updatedAt: $at,
		);
	}

	private function prune(DateTimeImmutable $now): void
	{
		$cutoff = $now->modify('-' . PostDeliveryRepository::RETENTION_SECONDS . ' seconds');
		foreach ($this->deliveries as $jobId => $delivery) {
			if ($delivery->updatedAt < $cutoff) {
				unset($this->deliveries[$jobId]);
			}
		}
	}
}
