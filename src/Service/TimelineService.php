<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\Links;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Timeline\HomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Domain\Timeline\TimelineEntryDeduplicator;
use AlohaSocial\Core\Domain\Timeline\TimelinePage;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;


/**
 * Reading timelines.
 *
 * Limits are clamped rather than rejected: a client asking for 500 posts gets
 * 40. Cursor timestamps must be canonical. The optional ID breaks ties for
 * posts published in the same second. Silently ignoring a bad cursor would
 * hand the client the first page again and it would loop.
 */
final class TimelineService
{
	public const DEFAULT_LIMIT = 20;

	public const MAX_LIMIT = 40;

	private readonly TimelinePageBudget $pageBudget;

	public function __construct(
		private readonly PostRepository $posts,
		private readonly HomeTimelineRepository $homeTimeline,
		private readonly ?ModerationPolicy $moderation = null,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		?TimelinePageBudget $pageBudget = null,
	) {
		$this->pageBudget = $pageBudget ?? TimelinePageBudget::defaults();
	}

	/**
	 * @return list<TimelineEntry>
	 *
	 * @throws InvalidCursorException
	 */
	public function home(
		string $userId,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		bool $hideBoosts = false,
	): array {
		return $this->homePage(
			$userId,
			$limit,
			$before,
			$beforeId,
			$hideReplies,
			$hideBoosts,
		)->entries;
	}

	/**
	 * The home timeline as a bounded page.
	 *
	 * Moderation and domain hides can reject most of a batch, so filling the
	 * requested number of unique entries used to mean scanning until the
	 * timeline ran dry. The scan now stops at `home_scan_limit` raw rows (or
	 * the caller's smaller `scanLimit`) and reports the raw resume cursor and
	 * whether the source is exhausted, so a caller can continue instead of
	 * repeating the read or stopping early.
	 *
	 * @throws InvalidCursorException
	 */
	public function homePage(
		string $userId,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		bool $hideBoosts = false,
		?int $scanLimit = null,
	): TimelinePage {
		$target = $this->clamp($limit);
		$cursor = $this->cursor($before, $beforeId);
		$budget = max(1, $scanLimit ?? $this->pageBudget->homeScanLimit);
		$entries = [];
		$scanned = 0;
		$resume = null;
		$exhausted = false;
		// Personal domain hides are a per-reader rule like a mute: the set is
		// loaded once and applied to both the entry author and a boosted
		// object's author. Local account ids carry no host, so they can never
		// match a hidden domain.
		$hiddenDomains = $this->hiddenDomains?->domainsFor($userId) ?? [];

		// A repository limits its raw union before collapsing duplicate boosts.
		// Keep reading older chunks until the caller has a full page of unique,
		// moderation-allowed entries, the timeline is exhausted, or the raw
		// scan budget is spent.
		while (count($entries) < $target && $scanned < $budget) {
			$batch = $this->homeTimeline->forUser(
				$userId,
				min($target, $budget - $scanned),
				$cursor,
				$hideReplies,
				$hideBoosts,
			);
			if ($batch === []) {
				$exhausted = true;
				break;
			}

			$scanned += count($batch);
			$last = $batch[array_key_last($batch)];
			$next = new TimelineCursor($last->publishedAt, $last->id);
			if (!$this->cursorAdvances($cursor, $next)) {
				$exhausted = true;
				break;
			}
			$cursor = $next;
			$resume = $next;

			$allowed = array_values(array_filter(
				$batch,
				fn (TimelineEntry $entry): bool => $this->moderation?->allowsActor($entry->authorId) !== false
					&& ($entry->objectAuthorId === null || $this->moderation?->allowsActor($entry->objectAuthorId) !== false)
					&& !DomainHides::actorIsHidden($hiddenDomains, $entry->authorId)
					&& ($entry->objectAuthorId === null || !DomainHides::actorIsHidden($hiddenDomains, $entry->objectAuthorId)),
			));
			$entries = TimelineEntryDeduplicator::deduplicateBoosts(array_merge($entries, $allowed));
		}

		return new TimelinePage(
			array_slice($entries, 0, $target),
			$scanned,
			$exhausted ? null : $resume,
			$exhausted,
		);
	}

	/**
	 * Direct posts sent by or addressed to the signed-in account.
	 *
	 * @return list<Post>
	 *
	 * @throws InvalidCursorException
	 */
	public function direct(
		string $userId,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
	): array {
		return $this->onlyAllowed($this->posts->directTimelineForUser(
			$userId,
			$this->clamp($limit),
			$this->cursor($before, $beforeId),
		));
	}

	/**
	 * @return list<Post>
	 *
	 * @throws InvalidCursorException
	 */
	public function public(
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		?MediaKind $mediaKind = null,
		?string $viewerId = null,
	): array
	{
		$cursor = $this->cursor($before, $beforeId);

		return $this->onlyAllowedForViewer(
			$this->posts->publicTimeline(
				$this->clamp($limit),
				$cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor,
				$cursor instanceof TimelineCursor ? $cursor->id : null,
				hideReplies: $hideReplies,
				mediaKind: $mediaKind,
			),
			$viewerId,
		);
	}

	/**
	 * Public posts carrying exactly one hashtag, newest first.
	 *
	 * @return list<Post>
	 *
	 * @throws InvalidHashtagException when the tag is empty or malformed
	 * @throws InvalidCursorException  when the cursor is malformed
	 */
	public function tag(
		string $tag,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		?string $viewerId = null,
	): array
	{
		$normalized = Hashtags::normalize($tag);
		if ($normalized === null) {
			throw new InvalidHashtagException($tag);
		}

		$cursor = $this->cursor($before, $beforeId);

		return $this->onlyAllowedForViewer(
			$this->posts->hashtagTimeline(
				$normalized,
				$this->clamp($limit),
				$cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor,
				$cursor instanceof TimelineCursor ? $cursor->id : null,
				$hideReplies,
			),
			$viewerId,
		);
	}

	/**
	 * Hashtags co-occurring with one tag on public posts.
	 *
	 * @return array<string, int> hashtag => distinct public post count
	 *
	 * @throws InvalidHashtagException when the tag is empty or malformed
	 */
	public function relatedTags(string $tag, int $limit = 10): array
	{
		$normalized = Hashtags::normalize($tag);
		if ($normalized === null) {
			throw new InvalidHashtagException($tag);
		}

		return $this->posts->relatedHashtags($normalized, max(1, min(50, $limit)));
	}

	/**
	 * Public posts carrying one link, newest first.
	 *
	 * The `url` parameter goes through the same normalization as index-time
	 * extraction, so a URL the repository would never store matches nothing.
	 * A malformed or unbounded URL is an empty page rather than an error: the
	 * reference feed answers the same way for a URL no post carries.
	 *
	 * @return list<Post>
	 *
	 * @throws InvalidCursorException when the cursor is malformed
	 */
	public function links(
		string $url,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		?string $viewerId = null,
	): array {
		$normalized = Links::normalize($url);
		if ($normalized === null) {
			return [];
		}

		$cursor = $this->cursor($before, $beforeId);

		return $this->onlyAllowedForViewer(
			$this->posts->linkTimeline(
				$normalized,
				$this->clamp($limit),
				$cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor,
				$cursor instanceof TimelineCursor ? $cursor->id : null,
				$hideReplies,
			),
			$viewerId,
		);
	}

	/**
	 * Public posts carrying any of the caller's followed tags.
	 *
	 * The tag list is already normalized and owned by the caller. An empty
	 * list is an empty timeline, not an error.
	 *
	 * @param list<string> $hashtags
	 *
	 * @return list<Post>
	 *
	 * @throws InvalidCursorException when the cursor is malformed
	 */
	public function followedTags(
		array $hashtags,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		?string $viewerId = null,
	): array {
		$cursor = $this->cursor($before, $beforeId);

		return $this->onlyAllowedForViewer(
			$this->posts->followedHashtagTimeline(
				$hashtags,
				$this->clamp($limit),
				$cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor,
				$cursor instanceof TimelineCursor ? $cursor->id : null,
				$hideReplies,
			),
			$viewerId,
		);
	}

	/**
	 * @param list<Post> $posts
	 *
	 * @return list<Post>
	 */
	private function onlyAllowed(array $posts): array
	{
		if ($this->moderation === null) {
			return $posts;
		}

		return array_values(array_filter(
			$posts,
			fn (Post $post): bool => $this->moderation->allowsActor($post->authorId),
		));
	}

	/**
	 * Moderation plus the signed-in reader's personal domain hides. Anonymous
	 * reads ($viewerId null) skip the hide lookup entirely.
	 *
	 * @param list<Post> $posts
	 *
	 * @return list<Post>
	 */
	private function onlyAllowedForViewer(array $posts, ?string $viewerId): array
	{
		$allowed = $this->onlyAllowed($posts);
		if ($viewerId === null || $this->hiddenDomains === null) {
			return $allowed;
		}

		$hidden = $this->hiddenDomains->domainsFor($viewerId);
		if ($hidden === []) {
			return $allowed;
		}

		return array_values(array_filter(
			$allowed,
			fn (Post $post): bool => !DomainHides::actorIsHidden($hidden, $post->authorId)
				&& ($post->remoteParentAuthorId === null || !DomainHides::actorIsHidden($hidden, $post->remoteParentAuthorId)),
		));
	}

	public function clamp(int $limit): int
	{
		return max(1, min(self::MAX_LIMIT, $limit));
	}

	/**
	 * @throws InvalidCursorException
	 */
	private function cursor(?string $before, ?string $beforeId = null): DateTimeImmutable|TimelineCursor|null
	{
		if ($before === null || trim($before) === '') {
			if ($beforeId !== null && trim($beforeId) !== '') {
				throw new InvalidCursorException($beforeId);
			}

			return null;
		}

		try {
			$timestamp = Time::parse(trim($before));
			if ($beforeId === null || trim($beforeId) === '') {
				return $timestamp;
			}

			return new TimelineCursor($timestamp, trim($beforeId));
		} catch (InvalidArgumentException) {
			throw new InvalidCursorException($before);
		}
	}

	private function cursorAdvances(DateTimeImmutable|TimelineCursor|null $current, TimelineCursor $next): bool
	{
		if ($current === null) {
			return true;
		}

		$time = $current instanceof TimelineCursor ? $current->publishedAt : $current;
		if ($next->publishedAt < $time) {
			return true;
		}

		return $current instanceof TimelineCursor
			&& $next->publishedAt == $time
			&& strcmp($next->id, $current->id) < 0;
	}
}
