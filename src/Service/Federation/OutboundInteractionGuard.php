<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

/**
 * Decides at dispatch time whether a queued interaction still describes the
 * logical state the peer should see.
 *
 * A delivery job is a snapshot from enqueue time. Between the enqueue and
 * the worker's attempt the local state may have moved on — an unlike after
 * a like, a relike after an undo — and sending the stale snapshot would
 * resurrect or erase a reaction the account already changed. The guard
 * re-reads the durable state and answers "still current?"; a stale job
 * completes without a request, which is also what makes a manual requeue of
 * old work safe.
 */
interface OutboundInteractionGuard
{
	/**
	 * @param array<string, mixed> $descriptor the job's `guard` payload
	 *
	 * @throws InvalidJobPayloadException when the descriptor is malformed
	 */
	public function isCurrent(array $descriptor): bool;
}
