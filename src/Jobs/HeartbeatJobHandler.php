<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

/**
 * A handler that can run long enough to outlive its reservation.
 *
 * The worker passes a heartbeat callback: call it periodically during
 * long loops (per batch item or per unit of work). The callback renews
 * the lease when the renewal threshold has passed and returns whether
 * this worker still owns the reservation. When it returns false the
 * lease was lost (or could not be renewed): stop doing new work and
 * return — the worker then leaves the foreign reservation intact
 * instead of completing, failing or dead-lettering it. Returning
 * normally without ever calling the heartbeat keeps the plain
 * {@see JobHandler} behaviour.
 *
 * Cooperative by design: the core has no fork/thread to renew from
 * while a handler blocks, and handlers that already make bounded
 * batches (continuation-queued jobs, per-item HTTP deadlines well
 * under the reservation TTL) do not need it.
 */
interface HeartbeatJobHandler extends JobHandler
{
	/**
	 * @param callable(): bool $heartbeat renews the lease when due; false means the lease was lost and work must stop
	 */
	public function handleWithHeartbeat(Job $job, callable $heartbeat): void;
}
