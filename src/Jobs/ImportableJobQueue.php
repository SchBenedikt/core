<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use DateTimeImmutable;

/**
 * A queue a cutover import can restore rows into exactly as exported.
 *
 * This is a capability on top of {@see JobQueue}, in the same pattern as
 * {@see LeaseRenewableJobQueue}: a host queue that cannot honour it keeps
 * working unchanged, and importers simply report the queue section as
 * deferred there instead of pushing duplicates. `push()` alone cannot
 * serve an import: it generates a fresh id, so a re-run after a crash
 * would duplicate deliveries instead of converging.
 */
interface ImportableJobQueue extends JobQueue
{
	/**
	 * Store an imported job exactly as exported: same id, type, payload,
	 * availability and attempt budget. A reservation is never restored
	 * (imported jobs are pending, or dead when $deadAt is given), because
	 * the exporting worker is gone. Returns false — and stores nothing —
	 * when the id is already known in any state, which is what makes a
	 * cutover import restartable.
	 */
	public function pushImported(Job $job, ?DateTimeImmutable $deadAt = null): bool;

	/**
	 * Every stored job (pending, reserved and dead-lettered) in
	 * availability order, with the dead-letter time where one
	 * exists. This is the cutover-export enumeration; a reserved
	 * job exports as pending (its reservation does not survive a
	 * move). Hosts implementing this capability get queue export
	 * for free alongside import.
	 *
	 * @return list<array{job: Job, deadAt: ?DateTimeImmutable}>
	 */
	public function jobsForExport(): array;
}
