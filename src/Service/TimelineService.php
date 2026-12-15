<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\Links;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Moderation\BatchModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Timeline\HomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Domain\Timeline\TimelineEntryDeduplicator;
use AlohaSocial\Core\Domain\Timeline\TimelinePage;
use AlohaSocial\Core\Domain\Timeline\TimelineScope;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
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
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemotePostAccess $remoteAccess = null,
		private readonly ?MuteService $mutes = null,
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

			// One moderation probe set for the whole scanned chunk instead
			// of two per entry (see {@see BatchModerationPolicy}).
			$allowedActors = $this->batchAllowsActors($batch);
			$allowed = array_values(array_filter(
				$batch,
				fn (TimelineEntry $entry): bool => $this->entryActorAllowed($allowedActors, $entry->authorId)
					&& ($entry->objectAuthorId === null || $this->entryActorAllowed($allowedActors, $entry->objectAuthorId))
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
	 * @return list<Post|RemotePost>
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
		TimelineScope $scope = TimelineScope::Local,
	): array
	{
		$limit = $this->clamp($limit);
		$cursor = $this->cursor($before, $beforeId);
		$beforeTime = $cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor;
		$beforeKey = $cursor instanceof TimelineCursor ? $cursor->id : null;

		$remote = $this->remoteRows(
			$scope,
			$mediaKind,
			fn (): array => $this->remotePosts?->publicTimeline($limit, $cursor, $hideReplies) ?? [],
		);

		if ($remote === null) {
			return $scope === TimelineScope::Federated
				? []
				: $this->onlyAllowedForViewer(
				$this->posts->publicTimeline(
					$limit,
					$beforeTime,
					$beforeKey,
					hideReplies: $hideReplies,
					mediaKind: $mediaKind,
				),
				$viewerId,
			);
		}

		$local = $scope === TimelineScope::Federated
			? []
			: $this->posts->publicTimeline($limit, $beforeTime, $beforeKey, hideReplies: $hideReplies);

		return $this->mergeRows($local, $remote, $limit, $viewerId);
	}

	/**
	 * Public posts carrying exactly one hashtag, newest first.
	 *
	 * @return list<Post|RemotePost>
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
		TimelineScope $scope = TimelineScope::Local,
		?string $after = null,
		?string $afterId = null,
	): array
	{
		$normalized = Hashtags::normalize($tag);
		if ($normalized === null) {
			throw new InvalidHashtagException($tag);
		}

		$limit = $this->clamp($limit);
		$cursor = $this->cursor($before, $beforeId);
		$beforeTime = $cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor;
		$beforeKey = $cursor instanceof TimelineCursor ? $cursor->id : null;
		$afterCursor = $this->cursor($after, $afterId);
		$afterTime = $afterCursor instanceof TimelineCursor ? $afterCursor->publishedAt : $afterCursor;
		$afterKey = $afterCursor instanceof TimelineCursor ? $afterCursor->id : null;

		$remote = $this->remoteRows(
			$scope,
			null,
			fn (): array => $this->remotePosts?->hashtagTimeline($normalized, $limit, $cursor, $hideReplies, $afterCursor) ?? [],
		);

		if ($remote === null) {
			return $scope === TimelineScope::Federated
				? []
				: $this->onlyAllowedForViewer(
				$this->posts->hashtagTimeline(
					$normalized,
					$limit,
					$beforeTime,
					$beforeKey,
					$hideReplies,
					$afterTime,
					$afterKey,
				),
				$viewerId,
			);
		}

		$local = $scope === TimelineScope::Federated
			? []
			: $this->posts->hashtagTimeline($normalized, $limit, $beforeTime, $beforeKey, $hideReplies, $afterTime, $afterKey);

		return $this->mergeRows($local, $remote, $limit, $viewerId);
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
	 * @return list<Post|RemotePost>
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
		TimelineScope $scope = TimelineScope::Local,
	): array {
		$limit = $this->clamp($limit);
		$cursor = $this->cursor($before, $beforeId);
		$beforeTime = $cursor instanceof TimelineCursor ? $cursor->publishedAt : $cursor;
		$beforeKey = $cursor instanceof TimelineCursor ? $cursor->id : null;

		$remote = $this->remoteRows(
			$scope,
			null,
			fn (): array => $this->remotePosts?->followedHashtagTimeline($hashtags, $limit, $cursor, $hideReplies) ?? [],
		);

		if ($remote === null) {
			return $scope === TimelineScope::Federated
				? []
				: $this->onlyAllowedForViewer(
				$this->posts->followedHashtagTimeline(
					$hashtags,
					$limit,
					$beforeTime,
					$beforeKey,
					$hideReplies,
				),
				$viewerId,
			);
		}

		$local = $scope === TimelineScope::Federated
			? []
			: $this->posts->followedHashtagTimeline($hashtags, $limit, $beforeTime, $beforeKey, $hideReplies);

		return $this->mergeRows($local, $remote, $limit, $viewerId);
	}

	/**
	 * The remote rows a scope asks for, or null when remote content cannot
	 * appear on this read at all.
	 *
	 * Three cases return null: the `local` scope, a `media` filter remote
	 * rows can never satisfy, and an assembly without a remote-post store.
	 * The `federated` scope still returns rows here — they are the whole
	 * page — while `all` merges them with the local store.
	 *
	 * @param callable(): list<RemotePost> $fetch
	 *
	 * @return list<RemotePost>|null
	 */
	private function remoteRows(TimelineScope $scope, ?MediaKind $mediaKind, callable $fetch): ?array
	{
		if ($scope === TimelineScope::Local || $mediaKind !== null || $this->remotePosts === null) {
			return null;
		}

		return $fetch();
	}

	/**
	 * Merges one local and one federated page into a single (time, key)
	 * ordered list, applying each row's own viewer rules first.
	 *
	 * Local and remote ids share one cursor namespace by string order, the
	 * same convention the engagement collections already use, so a cursor
	 * minted on a mixed page continues on either store without skipping or
	 * repeating a row.
	 *
	 * @param list<Post>       $local
	 * @param list<RemotePost> $remote
	 *
	 * @return list<Post|RemotePost>
	 */
	private function mergeRows(array $local, array $remote, int $limit, ?string $viewerId): array
	{
		$hidden = $viewerId === null ? [] : ($this->hiddenDomains?->domainsFor($viewerId) ?? []);
		$muted = $viewerId !== null && $this->mutes !== null
			? array_fill_keys($this->mutes->actorIds($viewerId), true)
			: [];

		$actorIds = [];
		foreach ($local as $post) {
			$actorIds[] = $post->authorId;
		}
		foreach ($remote as $post) {
			$actorIds[] = $post->actorId;
			$actorIds[] = $post->objectAuthorId ?? $post->actorId;
		}
		$allowedActors = $this->batchAllowsForIds($actorIds);

		$rows = [];
		foreach ($local as $post) {
			if ($this->postAllowed($post, $hidden, $allowedActors)) {
				$rows[] = ['at' => $post->publishedAt, 'key' => $post->id, 'row' => $post];
			}
		}
		foreach ($remote as $post) {
			if ($this->remoteAllowed($post, $viewerId, $hidden, $muted, $allowedActors)) {
				$rows[] = ['at' => $post->publishedAt, 'key' => $post->activityId, 'row' => $post];
			}
		}

		usort(
			$rows,
			static fn (array $a, array $b): int => $b['at'] <=> $a['at'] ?: strcmp($b['key'], $a['key']),
		);

		return array_values(array_map(
			static fn (array $row) => $row['row'],
			array_slice($rows, 0, $limit),
		));
	}

	/**
	 * The local row's viewer rule: global moderation plus the reader's
	 * personal domain hides. `$hidden` is empty for anonymous reads and for
	 * assemblies without a hide store, matching the previous behaviour.
	 *
	 * @param list<string> $hidden
	 * @param array<string, bool>|null $allowedActors precomputed batch decisions, null = per-actor checks
	 */
	private function postAllowed(Post $post, array $hidden, ?array $allowedActors = null): bool
	{
		if (!$this->entryActorAllowed($allowedActors, $post->authorId)) {
			return false;
		}

		return !DomainHides::actorIsHidden($hidden, $post->authorId)
			&& ($post->remoteParentAuthorId === null || !DomainHides::actorIsHidden($hidden, $post->remoteParentAuthorId));
	}

	/**
	 * The federated row's viewer rule, fail-closed on top of what the store
	 * already guarantees (`kind = post`, live, stored `public` audience):
	 * moderation and domain hides apply to the author and the announcing
	 * actor, the reader's mutes apply to both, and the shared remote read
	 * rule re-checks blocks in either direction. Without a remote-access
	 * service the block check cannot run, so the row stays hidden rather
	 * than shown unverified.
	 *
	 * @param list<string>          $hidden
	 * @param array<string, true>   $muted
	 * @param array<string, bool>|null $allowedActors precomputed batch decisions, null = per-actor checks
	 */
	private function remoteAllowed(RemotePost $post, ?string $viewerId, array $hidden, array $muted, ?array $allowedActors = null): bool
	{
		$authorId = $post->objectAuthorId ?? $post->actorId;

		if (!$this->entryActorAllowed($allowedActors, $authorId)
			|| !$this->entryActorAllowed($allowedActors, $post->actorId)
		) {
			return false;
		}

		if (DomainHides::actorIsHidden($hidden, $authorId)
			|| DomainHides::actorIsHidden($hidden, $post->actorId)
		) {
			return false;
		}

		if ($viewerId !== null
			&& (isset($muted[$authorId]) || isset($muted[$post->actorId]))
		) {
			return false;
		}

		return $this->remoteAccess !== null
			&& $this->remoteAccess->viewerMayRead($post, $viewerId);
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

		$allowedActors = $this->moderation instanceof BatchModerationPolicy
			? $this->moderation->allowsActors(array_map(static fn (Post $post): string => $post->authorId, $posts))
			: null;

		return array_values(array_filter(
			$posts,
			fn (Post $post): bool => $this->entryActorAllowed($allowedActors, $post->authorId),
		));
	}

	/**
	 * @param list<TimelineEntry> $entries
	 * @return array<string, bool>|null null when no policy or no batch support
	 */
	private function batchAllowsActors(array $entries): ?array
	{
		if (!$this->moderation instanceof BatchModerationPolicy) {
			return null;
		}
		$actorIds = [];
		foreach ($entries as $entry) {
			$actorIds[] = $entry->authorId;
			if ($entry->objectAuthorId !== null) {
				$actorIds[] = $entry->objectAuthorId;
			}
		}

		return $this->moderation->allowsActors($actorIds);
	}

	/**
	 * @param array<string, bool>|null $allowedActors
	 */
	private function entryActorAllowed(?array $allowedActors, string $actorId): bool
	{
		if ($allowedActors !== null) {
			return $allowedActors[$actorId] ?? $this->moderation?->allowsActor($actorId) !== false;
		}

		return $this->moderation?->allowsActor($actorId) !== false;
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
		$hidden = $viewerId === null ? [] : ($this->hiddenDomains?->domainsFor($viewerId) ?? []);
		$allowedActors = $this->batchAllowsForIds(array_map(
			static fn (Post $post): string => $post->authorId,
			$posts,
		));

		return array_values(array_filter(
			$posts,
			fn (Post $post): bool => $this->postAllowed($post, $hidden, $allowedActors),
		));
	}

	/**
	 * @param list<string> $actorIds
	 * @return array<string, bool>|null
	 */
	private function batchAllowsForIds(array $actorIds): ?array
	{
		return $this->moderation instanceof BatchModerationPolicy
			? $this->moderation->allowsActors($actorIds)
			: null;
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
