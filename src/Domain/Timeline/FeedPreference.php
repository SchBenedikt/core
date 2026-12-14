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

use function array_keys;
use function count;
use function in_array;
use function is_string;
use function preg_match;
use function strtolower;
use function trim;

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

	/**
	 * The content sources a timeline may show. `local` is this instance's own
	 * posts and boosts; `remote` is the federated rows already stored from
	 * ActivityPub and AT Protocol peers. There is no third value: the
	 * protocol an inbound row arrived on is not reliably recorded, so the
	 * filter can only promise the local/remote split the storage actually
	 * carries.
	 *
	 * @var list<string>
	 */
	public const SOURCES = ['local', 'remote'];

	public const SOURCE_LOCAL = 'local';

	public const SOURCE_REMOTE = 'remote';

	/**
	 * The most languages one preference may name; a longer list is a client
	 * bug, not a reading habit.
	 */
	public const MAX_LANGUAGES = 32;

	public bool $hideReplies;

	public string $replyMode;

	/** @var list<string> */
	public array $sources;

	/** @var list<string> normalized lowercase BCP 47 tags; empty means every language */
	public array $languages;

	/**
	 * @param list<string> $languages
	 * @param list<string> $sources
	 */
	public function __construct(
		public string $userId,
		bool $hideReplies,
		public bool $hideBoosts,
		public DateTimeImmutable $updatedAt,
		public string $threadSort = self::DEFAULT_THREAD_SORT,
		?string $replyMode = null,
		array $sources = self::SOURCES,
		array $languages = [],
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
		$this->sources = self::normalizeSources($sources);
		$this->languages = self::normalizeLanguages($languages);
	}

	public static function defaults(string $userId, DateTimeImmutable $now): self
	{
		return new self($userId, true, false, $now);
	}

	/**
	 * @param list<string>|null $languages
	 * @param list<string>|null $sources
	 */
	public function with(
		bool $hideReplies,
		bool $hideBoosts,
		string $threadSort,
		DateTimeImmutable $updatedAt,
		?string $replyMode = null,
		?array $sources = null,
		?array $languages = null,
	): self {
		return new self(
			userId: $this->userId,
			hideReplies: $hideReplies,
			hideBoosts: $hideBoosts,
			updatedAt: $updatedAt,
			threadSort: $threadSort,
			replyMode: $replyMode ?? $this->replyMode,
			sources: $sources ?? $this->sources,
			languages: $languages ?? $this->languages,
		);
	}

	/**
	 * Canonical source list: known values only, deduplicated, in declaration
	 * order. An empty result is rejected — a reader who hides every source
	 * has no timeline to configure.
	 *
	 * @param list<string> $sources
	 *
	 * @return list<string>
	 */
	public static function normalizeSources(array $sources): array
	{
		$normalized = [];
		foreach ($sources as $source) {
			if (!is_string($source) || !in_array($source, self::SOURCES, true)) {
				throw new InvalidArgumentException('A feed source must be local or remote.');
			}

			$normalized[$source] = true;
		}

		$result = [];
		foreach (self::SOURCES as $source) {
			if (isset($normalized[$source])) {
				$result[] = $source;
			}
		}

		if ($result === []) {
			throw new InvalidArgumentException('At least one feed source must stay visible.');
		}

		return $result;
	}

	/**
	 * Canonical language list: lowercase BCP 47 tags, deduplicated. An
	 * empty list means the reader applies no language filter.
	 *
	 * @param list<string> $languages
	 *
	 * @return list<string>
	 */
	public static function normalizeLanguages(array $languages): array
	{
		if (count($languages) > self::MAX_LANGUAGES) {
			throw new InvalidArgumentException('Too many feed languages.');
		}

		$normalized = [];
		foreach ($languages as $language) {
			if (!is_string($language)) {
				throw new InvalidArgumentException('A feed language must be a string.');
			}

			$tag = strtolower(trim($language));
			if (preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{1,8})*$/D', $tag) !== 1) {
				throw new InvalidArgumentException('A feed language must be a valid language tag.');
			}

			$normalized[$tag] = true;
		}

		return array_keys($normalized);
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
			'sources' => $this->sources,
			'languages' => $this->languages,
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
