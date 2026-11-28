<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One delivery of a local post's activity to one remote inbox.
 *
 * The row is keyed by the queue job id: the worker reports outcomes against
 * the job it reserved, and the job id is the only correlation both sides
 * share without growing the job payload. `host` is derived from the inbox
 * URL once at record time so reads never parse it again; `lastError` keeps
 * the queue's sanitized reason, never a response body.
 */
final readonly class PostDelivery
{
	public function __construct(
		public string $jobId,
		public string $postId,
		public string $inbox,
		public string $host,
		public PostDeliveryState $state,
		public int $attempts,
		public ?string $lastError,
		public DateTimeImmutable $createdAt,
		public DateTimeImmutable $updatedAt,
	) {
		if ($jobId === '' || $postId === '' || $inbox === '') {
			throw new InvalidArgumentException('A post delivery needs a job, a post and an inbox.');
		}

		if ($host === '') {
			throw new InvalidArgumentException('A post delivery needs the inbox host.');
		}

		if ($attempts < 0) {
			throw new InvalidArgumentException('A delivery cannot have negative attempts.');
		}
	}
}
