<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

/**
 * The transport diagnostics of one outgoing Follow edge.
 *
 * The worker reports outcomes against the queue job, but a follow edge has
 * exactly one logical delivery at a time, so the edge itself carries the
 * latest known state instead of a job-keyed side table. `lastError` keeps
 * the queue's sanitized reason, never a response body; `attempts` counts
 * the tries of the current delivery cycle and resets when the owner retries.
 */
final readonly class FollowDelivery
{
	public function __construct(
		public FollowDeliveryState $state,
		public int $attempts,
		public ?string $lastError,
		public DateTimeImmutable $updatedAt,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'state' => $this->state->value,
			'attempts' => $this->attempts,
			'last_error' => $this->lastError,
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
