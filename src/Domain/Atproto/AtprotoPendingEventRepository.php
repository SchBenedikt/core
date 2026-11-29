<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;

/**
 * The durable verification queue for destructive hints from unverified
 * sources.
 *
 * Rows are keyed by `(source, kind, subject)`: a repeated hint refreshes the
 * stored claim instead of queueing a duplicate. `recordAttempt` bumps the
 * attempt counter without removing the row, so a bounded reconciler can
 * retry without losing the claim.
 */
interface AtprotoPendingEventRepository
{
	/**
	 * Stores or refreshes the claim. Re-enqueueing the same subject keeps the
	 * original row and refreshes `receivedAt`.
	 */
	public function enqueue(AtprotoPendingEvent $event): void;

	/**
	 * The oldest pending claims first, bounded by `$limit`.
	 *
	 * @return list<AtprotoPendingEvent>
	 */
	public function pending(int $limit): array;

	/**
	 * Removes one claim after it was confirmed and applied, or dropped.
	 */
	public function remove(string $source, AtprotoPendingKind $kind, string $subject): void;

	/**
	 * Records one failed or successful re-check against a claim.
	 */
	public function recordAttempt(string $source, AtprotoPendingKind $kind, string $subject, DateTimeImmutable $at): void;
}
