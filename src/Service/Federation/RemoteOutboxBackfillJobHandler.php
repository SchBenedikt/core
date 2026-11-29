<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;

use function is_string;
use function mb_strlen;

/**
 * Runs one bounded batch of a scheduled remote outbox backfill.
 *
 * The payload carries only the actor id; everything else — the outbox URL,
 * the page cursor, the item offset and the batch limits — is re-read from
 * the durable checkpoint, so a replayed or delayed job can never redirect
 * the fetch somewhere the schedule did not approve. A malformed payload
 * dead-letters; a missing or finished checkpoint completes as a no-op.
 */
final class RemoteOutboxBackfillJobHandler implements JobHandler
{
	public function __construct(
		private readonly RemoteBackfillScheduler $scheduler,
	) {
	}

	public function handle(Job $job): void
	{
		$actorId = $job->payload['actor_id'] ?? null;
		if (!is_string($actorId) || $actorId === '' || mb_strlen($actorId) > 512) {
			throw new InvalidJobPayloadException(
				'A remote outbox backfill job needs an "actor_id" of at most 512 characters.',
			);
		}

		$this->scheduler->run($actorId);
	}
}
