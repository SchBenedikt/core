<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

/** Private per-account read anchors, keyed by feed name. */
interface FeedMarkerRepository
{
	public function find(string $userId, string $feed): ?FeedMarker;

	/**
	 * How many distinct feed names one account has markers for. The service
	 * bounds this so marker storage cannot grow without limit.
	 */
	public function countForUser(string $userId): int;

	/**
	 * Stores the marker, advancing the anchor only when it is newer than the
	 * stored one; an older or equal anchor leaves the row untouched.
	 */
	public function save(FeedMarker $marker): void;

	public function clear(string $userId, string $feed): void;
}
