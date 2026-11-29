<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

/**
 * Decides at dispatch time whether a queued delivery may still be sent
 * under the account's current relationship policy.
 *
 * A delivery job snapshots the recipient set at enqueue time. Between the
 * enqueue and the worker's attempt the local account may have blocked the
 * actor — or the actor may have blocked the account — and sending anyway
 * would leak an activity the current policy forbids. The guard re-reads
 * the durable edges and answers with a stable reason when the job must be
 * dropped; null means the delivery may proceed.
 */
interface OutboundPolicyGuard
{
	/**
	 * @param array<string, mixed> $descriptor the job's `policy` payload
	 *
	 * @return ?string a stable drop reason, or null when delivery is allowed
	 *
	 * @throws InvalidJobPayloadException when the descriptor is malformed
	 */
	public function dropReason(array $descriptor): ?string;
}
