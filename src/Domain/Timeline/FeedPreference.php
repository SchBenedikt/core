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

use function in_array;

/**
 * One reader's persisted feed display preferences.
 *
 * These are display choices, never authorization: a filter only decides
 * what a timeline shows the reader who set it, and every entry still passes
 * the same visibility, block and warning checks as before. The defaults
 * preserve the historical behaviour — replies hidden, boosts shown, threads
 * oldest-first — so a reader who never opens the settings sees no change.
 */
final readonly class FeedPreference
{
	/**
	 * The reply orders a reader may pick for a thread. `hotness` is accepted
	 * for compatibility and currently falls back to `oldest`, matching the
	 * reference clients' behaviour.
	 *
	 * @var list<string>
	 */
	public const THREAD_SORTS = ['oldest', 'newest', 'most-likes', 'random', 'hotness'];

	public const DEFAULT_THREAD_SORT = 'oldest';

	public function __construct(
		public string $userId,
		public bool $hideReplies,
		public bool $hideBoosts,
		public DateTimeImmutable $updatedAt,
		public string $threadSort = self::DEFAULT_THREAD_SORT,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A feed preference needs a user.');
		}

		if (!in_array($threadSort, self::THREAD_SORTS, true)) {
			throw new InvalidArgumentException('A thread sort must be a known order.');
		}
	}

	public static function defaults(string $userId, DateTimeImmutable $now): self
	{
		return new self($userId, true, false, $now);
	}

	public function with(bool $hideReplies, bool $hideBoosts, string $threadSort, DateTimeImmutable $updatedAt): self
	{
		return new self(
			userId: $this->userId,
			hideReplies: $hideReplies,
			hideBoosts: $hideBoosts,
			updatedAt: $updatedAt,
			threadSort: $threadSort,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'hide_replies' => $this->hideReplies,
			'hide_boosts' => $this->hideBoosts,
			'thread_sort' => $this->threadSort,
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
