<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Durable checkpoints of remote outbox backfills, one row per actor.
 *
 * The store is what makes a queued backfill resumable: the job carries only
 * the actor id, and the handler re-reads the checkpoint before any network
 * access. A missing row means the job was not scheduled through
 * {@see \AlohaSocial\Core\Service\Federation\RemoteBackfillScheduler} and
 * cannot be honoured.
 */
interface RemoteBackfillCheckpointStore
{
	public function find(string $actorId): ?RemoteBackfillCheckpoint;

	public function save(RemoteBackfillCheckpoint $checkpoint): void;
}
