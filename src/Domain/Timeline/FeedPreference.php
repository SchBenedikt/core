<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One reader's persisted feed display preferences.
 *
 * These are display choices, never authorization: a filter only decides
 * what a timeline shows the reader who set it, and every entry still passes
 * the same visibility, block and warning checks as before. The defaults
 * preserve the historical behaviour — replies hidden, boosts shown — so a
 * reader who never opens the settings sees no change.
 */
final readonly class FeedPreference
{
	public function __construct(
		public string $userId,
		public bool $hideReplies,
		public bool $hideBoosts,
		public DateTimeImmutable $updatedAt,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A feed preference needs a user.');
		}
	}

	public static function defaults(string $userId, DateTimeImmutable $now): self
	{
		return new self($userId, true, false, $now);
	}

	public function with(bool $hideReplies, bool $hideBoosts, DateTimeImmutable $updatedAt): self
	{
		return new self(userId: $this->userId, hideReplies: $hideReplies, hideBoosts: $hideBoosts, updatedAt: $updatedAt);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'hide_replies' => $this->hideReplies,
			'hide_boosts' => $this->hideBoosts,
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
