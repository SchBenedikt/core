<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

/**
 * The durable progress of one actor's outbox backfill.
 *
 * The row is the resume point: the queued job payload carries only the actor
 * id, and every batch re-reads this row before touching the network, so a
 * restart or a replayed job continues from the stored cursor instead of
 * starting over. The item counters are cumulative across batches and feed
 * the final {@see \AlohaSocial\Core\Service\Federation\BackfillReport} shape;
 * they are diagnostics, not correctness — a replayed batch may count an item
 * twice without storing it twice.
 */
final readonly class RemoteBackfillCheckpoint
{
	public function __construct(
		public string $actorId,
		public string $outboxUrl,
		public RemoteBackfillState $state,
		public ?RemoteBackfillCursor $cursor,
		public int $maxItems,
		public int $maxPages,
		public int $pages,
		public int $items,
		public int $stored,
		public int $duplicates,
		public int $skipped,
		public ?string $lastError,
		public DateTimeImmutable $createdAt,
		public DateTimeImmutable $updatedAt,
	) {
	}

	/**
	 * A fresh run: no cursor yet, all counters at zero.
	 */
	public static function begin(
		string $actorId,
		string $outboxUrl,
		int $maxItems,
		int $maxPages,
		DateTimeImmutable $now,
	): self {
		return new self(
			$actorId,
			$outboxUrl,
			RemoteBackfillState::Running,
			null,
			$maxItems,
			$maxPages,
			0,
			0,
			0,
			0,
			0,
			null,
			$now,
			$now,
		);
	}

	/**
	 * Records one finished batch and moves the cursor forward.
	 */
	public function progress(
		RemoteBackfillCursor $cursor,
		int $pages,
		int $items,
		int $stored,
		int $duplicates,
		int $skipped,
		RemoteBackfillState $state,
		DateTimeImmutable $now,
	): self {
		return new self(
			$this->actorId,
			$this->outboxUrl,
			$state,
			$cursor,
			$this->maxItems,
			$this->maxPages,
			$this->pages + $pages,
			$this->items + $items,
			$this->stored + $stored,
			$this->duplicates + $duplicates,
			$this->skipped + $skipped,
			null,
			$this->createdAt,
			$now,
		);
	}

	/**
	 * Stops the run on a permanent refusal; the cursor stays so a later
	 * schedule can decide whether to resume or restart.
	 */
	public function fail(string $reason, DateTimeImmutable $now): self
	{
		return new self(
			$this->actorId,
			$this->outboxUrl,
			RemoteBackfillState::Failed,
			$this->cursor,
			$this->maxItems,
			$this->maxPages,
			$this->pages,
			$this->items,
			$this->stored,
			$this->duplicates,
			$this->skipped,
			$reason,
			$this->createdAt,
			$now,
		);
	}
}
