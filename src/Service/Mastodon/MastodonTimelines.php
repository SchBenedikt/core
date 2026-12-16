<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Post\BatchBoostLookup;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\ReplyAudienceService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;
use DateTimeImmutable;

/**
 * Timeline endpoints of the Mastodon compatibility API: public, hashtag
 * and home timelines with their reply-visibility and cursor rules.
 * Extracted verbatim from MastodonService; shared plumbing (enablement,
 * clamps, cursors, feed preference, remote-poll presentation, hidden
 * domains) resolves through MastodonSupport.
 */

final class MastodonTimelines
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly Config $config,
		private readonly PostRepository $posts,
		private readonly MastodonPresenter $presenter,
		private readonly ?TimelineService $homeTimelines,
		private readonly ?BoostRepository $boosts,
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?FollowingRepository $followingRepository,
		private readonly ?LocalRelationshipService $relationships,
		private readonly ?AtprotoFollowRepository $atprotoFollows,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function publicTimeline(int $limit, ?string $maxId, ?string $sinceId, ?string $minId, ?string $userId = null): array
	{
		$this->support->requireEnabled();
		[$before, $beforeId, $after, $afterId] = $this->support->cursor($maxId, $sinceId ?? $minId);

		$posts = $this->posts->publicTimeline(
			$this->support->clamp($limit),
			$before,
			$beforeId,
			$after,
			$afterId,
			hideReplies: $this->replyMode($userId) === FeedPreference::REPLY_MODE_NONE,
		);

		$posts = $this->visibleReplies($posts, $userId);

		// This surface only ever serves local posts, so a stored `remote`
		// source selection empties it and `local` keeps it; languages apply
		// per row. Both are display choices on top of the same visibility
		// rules, exactly as on the native public timeline.
		$preference = $this->support->feedPreference($userId);
		$posts = FeedDisplayFilter::rows(
			$posts,
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		return $this->presenter->statuses($this->support->withoutHiddenDomains($posts, $userId), $userId);
	}

	/**
	 * Public local statuses carrying a hashtag, in the Mastodon status shape.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function hashtagTimeline(string $tag, int $limit, ?string $maxId, ?string $userId, ?string $sinceId = null, ?string $minId = null): array
	{
		$this->support->requireEnabled();
		if ($this->homeTimelines === null) {
			throw new MastodonRequestException(503, 'timeline_not_configured', 'Hashtag timeline storage is not configured.');
		}
		$since = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		if ($maxId !== null && $maxId !== '' && $since !== null) {
			throw new MastodonRequestException(422, 'validation_failed', 'max_id and since_id/min_id cannot be combined.');
		}
		[$before, $beforeId] = [null, null];
		if ($maxId !== null && $maxId !== '') {
			$post = $this->support->cursorPost($maxId);
			$before = $post->publishedAt;
			$beforeId = $post->id;
		}
		[$after, $afterId] = [null, null];
		if ($since !== null) {
			$post = $this->support->cursorPost($since);
			$after = $post->publishedAt;
			$afterId = $post->id;
		}

		try {
			$posts = $this->homeTimelines->tag(
				$tag,
				$this->support->clamp($limit),
				$before?->format('Y-m-d\\TH:i:s\\Z'),
				$beforeId,
				hideReplies: $this->replyMode($userId) === FeedPreference::REPLY_MODE_NONE,
				viewerId: $userId,
				after: $after?->format('Y-m-d\\TH:i:s\\Z'),
				afterId: $afterId,
			);
		} catch (\AlohaSocial\Core\Service\InvalidHashtagException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		$posts = $this->visibleReplies($posts, $userId);

		$preference = $this->support->feedPreference($userId);
		$posts = FeedDisplayFilter::rows(
			$posts,
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		return $this->presenter->statuses($posts, $userId);
	}

	/**
	 * The authenticated account's combined local and followed-remote timeline.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function homeTimeline(string $userId, int $limit, ?string $maxId, ?string $sinceId, ?string $minId = null): array
	{
		$this->support->requireEnabled();
		if ($this->homeTimelines === null || $this->remotePosts === null) {
			throw new MastodonRequestException(503, 'timeline_not_configured', 'Home timeline storage is not configured.');
		}

		$sinceId = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		if ($maxId !== null && $maxId !== '' && $sinceId !== null) {
			throw new MastodonRequestException(422, 'validation_failed', 'max_id and since_id/min_id cannot be combined.');
		}

		$cursorId = null;
		$cursorTime = null;
		if ($maxId !== null && $maxId !== '') {
			[$cursorTime, $cursorId] = $this->homeCursor($userId, $maxId);
		}

		$after = null;
		$afterId = null;
		if ($sinceId !== null && $sinceId !== '') {
			[$after, $afterId] = $this->homeCursor($userId, $sinceId);
		}

		// The compatibility timeline gets the same bounded scan as the native
		// one: a page may come back short when moderation rejects a long run,
		// and the Link header still lets the client continue from the last
		// visible status. A stored feed preference steers replies and boosts;
		// without one the historical Mastodon surface keeps showing both.
		$preference = $this->support->feedPreference($userId);
		$replyMode = $preference?->replyMode ?? FeedPreference::REPLY_MODE_ALL;
		$entries = $this->homeTimelines->homePage(
			$userId,
			$this->support->clamp($limit),
			$cursorTime?->format('Y-m-d\\TH:i:s\\Z'),
			$cursorId,
			hideReplies: $replyMode === FeedPreference::REPLY_MODE_NONE,
			hideBoosts: $preference?->hideBoosts ?? false,
			scanLimit: TimelinePageBudget::fromConfig($this->config)->homeScanLimit,
		)->entries;

		$followedReplies = $replyMode === FeedPreference::REPLY_MODE_FOLLOWED
			? $this->replyAudience()?->followedSet($userId)
			: null;
		if ($followedReplies !== null) {
			$entries = array_values(array_filter(
				$entries,
				static fn (TimelineEntry $entry): bool => !ReplyAudienceService::isHiddenReply($entry, $followedReplies),
			));
		}

		// The stored source/language preferences apply here exactly as on the
		// native home timeline; the compatibility surface has no per-request
		// override, matching how it already treats reply_mode.
		$entries = FeedDisplayFilter::entries(
			$entries,
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		if ($after !== null && $afterId !== null) {
			$entries = array_values(array_filter($entries, static fn (TimelineEntry $entry): bool =>
				$entry->publishedAt > $after
				|| ($entry->publishedAt == $after && strcmp($entry->id, $afterId) > 0)
			));
		}

		// Classify the page first so every cached remote object is projected in
		// one batched hydration pass. Local and remote rows are pre-loaded in
		// bounded batches too: a page otherwise cost one find per entry plus
		// one per remote boost's target object.
		$jobs = [];
		$remoteToProject = [];
		$entryIds = array_map(static fn (TimelineEntry $entry): string => $entry->id, $entries);
		$remoteById = $this->remotePosts->findByActivityIds($entryIds);
		$localIds = $entryIds;
		foreach ($entries as $boostEntry) {
			if ($boostEntry->isBoost()) {
				$localIds[] = $boostEntry->objectId;
			}
		}
		$localById = $this->posts->findMany($localIds);
		$remoteBoostObjectIds = [];
		foreach ($remoteById as $remoteRow) {
			if ($remoteRow->isBoost()) {
				$remoteBoostObjectIds[] = $remoteRow->objectId;
			}
		}
		$remoteBoostObjects = $remoteBoostObjectIds === []
			? []
			: $this->remotePosts->findPostsByObjectIds($remoteBoostObjectIds);

		// Boost rows for the page load in one batch when the repository
		// supports it (see {@see BatchBoostLookup}); hosts without the
		// capability keep the per-id fallback in the loop below.
		$boostIds = [];
		foreach ($entries as $boostEntry) {
			if ($boostEntry->isBoost()) {
				$boostIds[] = $boostEntry->id;
			}
		}
		$boostsById = $this->boosts instanceof BatchBoostLookup
			? $this->boosts->findManyByIds($boostIds)
			: null;

		foreach ($entries as $entry) {
			if ($entry->isBoost()) {
				$boost = $boostsById !== null
					? ($boostsById[$entry->id] ?? null)
					: $this->boosts?->find($entry->id);
				if ($boost !== null) {
					$post = $localById[$entry->objectId] ?? null;
					if ($post !== null && !$post->isDeleted()) {
						$jobs[] = ['boost' => [$boost, $post]];
					}
					continue;
				}
			}

			$localPost = $localById[$entry->id] ?? null;
			if ($localPost !== null && !$localPost->isDeleted()) {
				$jobs[] = ['local' => $localPost];
				continue;
			}

			$remote = $remoteById[$entry->id] ?? null;
			if ($remote === null || $remote->deletedAt !== null) {
				continue;
			}

			if ($remote->isBoost()) {
				$object = $remoteBoostObjects[$remote->objectId] ?? null;
				if ($object === null || $object->deletedAt !== null) {
					continue;
				}

				$jobs[] = ['remote_boost' => [$remote, $object]];
				$remoteToProject[$object->activityId] = $object;
				continue;
			}

			$jobs[] = ['remote' => $remote];
			$remoteToProject[$remote->activityId] = $remote;
		}

		$remoteStatuses = $remoteToProject === []
			? []
			: $this->presenter->remoteStatuses(array_values($remoteToProject), $userId);

		// Local posts present in one batched pass so counts and viewer
		// flags load per page, not per entry; boost entries present through
		// boostStatuses(), which batches originals, booster accounts and
		// the mute set the same way. The AI-hide filter stays off here:
		// this loop historically presented through the singular projection,
		// which never filtered list entries by that preference.
		$localToPresent = [];
		$boostPairs = [];
		foreach ($jobs as $job) {
			if (isset($job['local'])) {
				$localToPresent[$job['local']->id] = $job['local'];
			} elseif (isset($job['boost'])) {
				$boostPairs[] = $job['boost'];
			}
		}
		$localStatuses = [];
		if ($localToPresent !== []) {
			foreach ($this->presenter->statuses(array_values($localToPresent), $userId, filterAiHidden: false) as $presented) {
				$localStatuses[(string) $presented['id']] = $presented;
			}
		}
		$boostStatuses = $boostPairs === [] ? [] : $this->presenter->boostStatuses($boostPairs, $userId);
		$remoteBoostAccounts = [];
		foreach ($jobs as $job) {
			if (isset($job['remote_boost'])) {
				$actorId = $job['remote_boost'][0]->actorId;
				$remoteBoostAccounts[$actorId] ??= $this->presenter->actorAccount($actorId);
			}
		}

		$statuses = [];
		foreach ($jobs as $job) {
			if (isset($job['boost'])) {
				[$boost, $post] = $job['boost'];
				$statuses[] = $boostStatuses[$boost->id] ?? $this->presenter->boostStatus($boost, $post, $userId);
				continue;
			}

			if (isset($job['local'])) {
				$status = $localStatuses[$job['local']->id] ?? null;
				if ($status !== null) {
					$statuses[] = $status;
				}
				continue;
			}

			if (isset($job['remote_boost'])) {
				[$remote, $object] = $job['remote_boost'];
				$original = $remoteStatuses[$object->activityId] ?? null;
				if ($original !== null) {
					$statuses[] = $this->presenter->remoteBoostStatus(
						$remote,
						$this->support->withRemotePoll($original, $object, $userId),
						$remoteBoostAccounts[$remote->actorId] ?? null,
					);
				}
				continue;
			}

			$remote = $job['remote'];
			$status = $remoteStatuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$statuses[] = $this->support->withRemotePoll($status, $remote, $userId);
			}
		}

		return $statuses;
	}

	/**
	 * The reply mode the compatibility surface runs with. Like the native
	 * API the stored preference is the default and there is no per-request
	 * override; a reader who never saved one keeps the historical Mastodon
	 * behaviour of showing replies.
	 */
	private function replyMode(?string $userId): string
	{
		return $this->support->feedPreference($userId)?->replyMode ?? FeedPreference::REPLY_MODE_ALL;
	}

	/**
	 * The audience service for the `followed` reply mode, built lazily from
	 * the follow graphs this service already holds. Null when no graph is
	 * wired, in which case `followed` degrades to `all` — a display choice,
	 * never an authorization one.
	 */
	private function replyAudience(): ?ReplyAudienceService
	{
		if ($this->followingRepository === null && $this->atprotoFollows === null && $this->relationships === null) {
			return null;
		}

		return new ReplyAudienceService($this->followingRepository, $this->atprotoFollows, $this->relationships);
	}

	/**
	 * Applies the `followed` reply mode to a page of local/remote posts.
	 *
	 * @param list<Post|RemotePost> $posts
	 *
	 * @return list<Post|RemotePost>
	 */
	private function visibleReplies(array $posts, ?string $userId): array
	{
		if ($this->replyMode($userId) !== FeedPreference::REPLY_MODE_FOLLOWED || $userId === null) {
			return $posts;
		}

		$followed = $this->replyAudience()?->followedSet($userId);

		return ReplyAudienceService::visiblePosts($posts, $followed);
	}

	/**
	 * Resolve a Mastodon status id to a cursor that is present in this user's
	 * home timeline. Foreign and pending-follow rows cannot be used as cursors.
	 *
	 * @return array{0: DateTimeImmutable, 1: string}
	 */
	private function homeCursor(string $userId, string $id): array
	{
		$localFollowing = array_fill_keys($this->relationships?->localFollowingUserIds($userId) ?? [], true);
		$post = $this->posts->find($id);
		if ($post !== null && !$post->isDeleted()
			&& ($post->authorId === $userId || isset($localFollowing[$post->authorId]))
		) {
			return [$post->publishedAt, $post->id];
		}

		$boost = $this->boosts?->find($id);
		if ($boost !== null
			&& ($boost->userId === $userId || isset($localFollowing[$boost->userId]))
		) {
			return [$boost->createdAt, $boost->id];
		}

		$remote = $this->remotePosts?->findByActivityId($id)
			?? $this->remotePosts?->findPostByObjectId($id);
		if ($remote !== null && $remote->deletedAt === null
			&& $this->followingRepository?->find($userId, $remote->actorId)?->state === FollowState::Accepted
		) {
			return [$remote->publishedAt, $remote->activityId];
		}

		throw new MastodonRequestException(404, 'not_found', 'Home timeline cursor not found.');
	}

}
