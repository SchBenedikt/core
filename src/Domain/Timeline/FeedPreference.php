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
 *
 * `replyMode` is the source of truth for reply filtering and `hideReplies`
 * is its legacy projection: it stays true only while the mode is `none`, so
 * readers on the older `hide_replies` contract observe no change. The
 * `followed` mode keeps replies whose author the reader follows on any of
 * the local, ActivityPub or AT Protocol graphs; it is enforced per entry by
 * the timeline handlers, never inside the storage queries.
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

	/**
	 * How much reply content a timeline shows the reader.
	 *
	 * - `all`: every reply passes the usual visibility rules;
	 * - `followed`: only replies authored by an account the reader follows;
	 * - `none`: no replies at all (the historical default).
	 *
	 * @var list<string>
	 */
	public const REPLY_MODES = ['all', 'followed', 'none'];

	public const REPLY_MODE_ALL = 'all';

	public const REPLY_MODE_FOLLOWED = 'followed';

	public const REPLY_MODE_NONE = 'none';

	public bool $hideReplies;

	public string $replyMode;

	public function __construct(
		public string $userId,
		bool $hideReplies,
		public bool $hideBoosts,
		public DateTimeImmutable $updatedAt,
		public string $threadSort = self::DEFAULT_THREAD_SORT,
		?string $replyMode = null,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A feed preference needs a user.');
		}

		if (!in_array($threadSort, self::THREAD_SORTS, true)) {
			throw new InvalidArgumentException('A thread sort must be a known order.');
		}

		$mode = $replyMode ?? ($hideReplies ? self::REPLY_MODE_NONE : self::REPLY_MODE_ALL);
		if (!in_array($mode, self::REPLY_MODES, true)) {
			throw new InvalidArgumentException('A reply mode must be a known mode.');
		}

		// The mode wins over the legacy flag so the two can never disagree:
		// `followed` and `all` both leave replies for the per-entry filter,
		// only `none` removes them inside the storage queries.
		$this->replyMode = $mode;
		$this->hideReplies = $mode === self::REPLY_MODE_NONE;
	}

	public static function defaults(string $userId, DateTimeImmutable $now): self
	{
		return new self($userId, true, false, $now);
	}

	public function with(
		bool $hideReplies,
		bool $hideBoosts,
		string $threadSort,
		DateTimeImmutable $updatedAt,
		?string $replyMode = null,
	): self {
		return new self(
			userId: $this->userId,
			hideReplies: $hideReplies,
			hideBoosts: $hideBoosts,
			updatedAt: $updatedAt,
			threadSort: $threadSort,
			replyMode: $replyMode ?? $this->replyMode,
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
			'reply_mode' => $this->replyMode,
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
