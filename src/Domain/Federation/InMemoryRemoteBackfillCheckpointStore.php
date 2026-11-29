<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * The backfill checkpoint store in memory, for tests and the reference
 * assembly. One row per actor, like the SQL adapter.
 */
final class InMemoryRemoteBackfillCheckpointStore implements RemoteBackfillCheckpointStore
{
	/**
	 * @var array<string, RemoteBackfillCheckpoint>
	 */
	private array $checkpoints = [];

	public function find(string $actorId): ?RemoteBackfillCheckpoint
	{
		return $this->checkpoints[$actorId] ?? null;
	}

	public function save(RemoteBackfillCheckpoint $checkpoint): void
	{
		$this->checkpoints[$checkpoint->actorId] = $checkpoint;
	}
}
