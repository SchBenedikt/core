<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One delivery of a local interaction — a Like, Undo, Announce or emoji
 * reaction — to one remote inbox.
 *
 * The row is keyed by the queue job id, like {@see PostDelivery}: the worker
 * reports outcomes against the job it reserved. `subjectId` is the local
 * account that owns the interaction, `actorId`/`objectId`/`activityId` name
 * the remote side of it, and `activityType` keeps the ActivityPub verb so a
 * reader can tell an Undo from the activity it reverses without decoding
 * the stored payload (which is never stored here).
 *
 * `lastError` keeps the queue's sanitized reason, never a response body;
 * for a `dropped` row it carries the policy reason instead.
 */
final readonly class InteractionDelivery
{
	public function __construct(
		public string $jobId,
		public string $subjectId,
		public string $actorId,
		public string $objectId,
		public string $activityId,
		public string $activityType,
		public string $inbox,
		public string $host,
		public InteractionDeliveryState $state,
		public int $attempts,
		public ?string $lastError,
		public DateTimeImmutable $createdAt,
		public DateTimeImmutable $updatedAt,
	) {
		if ($jobId === '' || $subjectId === '' || $actorId === '' || $objectId === '') {
			throw new InvalidArgumentException('An interaction delivery needs a job, a subject, an actor and an object.');
		}

		if ($activityId === '' || $activityType === '' || $inbox === '' || $host === '') {
			throw new InvalidArgumentException('An interaction delivery needs an activity, an inbox and its host.');
		}

		if ($attempts < 0) {
			throw new InvalidArgumentException('A delivery cannot have negative attempts.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'job_id' => $this->jobId,
			'subject_id' => $this->subjectId,
			'actor_id' => $this->actorId,
			'object_id' => $this->objectId,
			'activity_id' => $this->activityId,
			'activity_type' => $this->activityType,
			'inbox' => $this->inbox,
			'host' => $this->host,
			'state' => $this->state->value,
			'attempts' => $this->attempts,
			'last_error' => $this->lastError,
			'created_at' => Time::format($this->createdAt),
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
