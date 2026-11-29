<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * One local account the host offers for discovery.
 *
 * The core cannot enumerate accounts: the host decides who opted in to
 * discoverability and in which order (for example most recently active).
 * `$reason` is an optional host-provided explanation shown with a
 * suggestion, such as "active this week"; it is display text, never an
 * authorization input.
 */
final readonly class DiscoverableAccount
{
	public const MAX_USER_LENGTH = 255;

	public const MAX_REASON_LENGTH = 255;

	public function __construct(
		public string $userId,
		public ?string $reason = null,
	) {
		if ($userId === '' || mb_strlen($userId) > self::MAX_USER_LENGTH) {
			throw new InvalidArgumentException('A discoverable account needs a bounded user id.');
		}

		if ($reason !== null
			&& ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > self::MAX_REASON_LENGTH)
		) {
			throw new InvalidArgumentException('A discoverable account reason is invalid.');
		}
	}
}
