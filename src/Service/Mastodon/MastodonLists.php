<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Post\BatchBoostLookup;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\AccountList;
use AlohaSocial\Core\Domain\Timeline\AccountListMemberNotEligibleException;
use AlohaSocial\Core\Domain\Timeline\AccountListNotFoundException;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\ListRepliesPolicy;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\MuteService;
use DateTimeImmutable;

/**
 * Account-list endpoints of the Mastodon compatibility API: list CRUD,
 * membership, and the list timeline with its reply/remote inclusion
 * rules. Extracted verbatim from MastodonService; shared plumbing
 * (clamps, feed preference, account paging, remote-poll presentation)
 * resolves through MastodonSupport.
 */

final class MastodonLists
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly ?AccountListService $lists,
		private readonly PostRepository $posts,
		private readonly ?BoostRepository $boosts,
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?MuteService $mutes,
		private readonly ?LocalRelationshipService $relationships,
		private readonly ?LocalActorDirectory $localActors,
		private readonly ?FollowingRepository $followingRepository,
		private readonly ?AtprotoFollowRepository $atprotoFollows,
		private readonly ?BlockRepository $blocks,
		private readonly ?InboundBlockRepository $inboundBlocks,
		private readonly MastodonPresenter $presenter,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function lists(string $userId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		return array_map(
			static fn (AccountList $list): array => $list->toArray(),
			$this->requireLists()->lists($userId),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function list(string $userId, string $listId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		return $this->listEntity($this->ownedList($userId, $listId));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createList(
		string $userId,
		?string $title,
		?string $repliesPolicy = null,
		?bool $exclusive = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		return $this->listEntity($this->requireLists()->create(
			$userId,
			$title,
			$repliesPolicy,
			$exclusive,
		));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function updateList(
		string $userId,
		string $listId,
		?string $title = null,
		?string $repliesPolicy = null,
		?bool $exclusive = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		try {
			return $this->listEntity($this->requireLists()->update(
				$userId,
				$listId,
				$title,
				$repliesPolicy,
				$exclusive,
			));
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	public function deleteList(string $userId, string $listId): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		try {
			$this->requireLists()->delete($userId, $listId);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listAccounts(
		string $userId,
		string $listId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		try {
			$memberIds = $this->requireLists()->memberIds($userId, $listId);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}

		return $this->support->accountPage(
			$memberIds,
			$limit,
			$maxId,
			$sinceId,
			$minId,
		);
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function addListAccounts(string $userId, string $listId, array $accountIds): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		try {
			$this->requireLists()->addMembers($userId, $listId, $accountIds);
		} catch (AccountListMemberNotEligibleException) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function removeListAccounts(string $userId, string $listId, array $accountIds): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		try {
			$this->requireLists()->removeMembers($userId, $listId, $accountIds);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * The caller's private list timeline.
	 *
	 * A list may contain local accounts, followed ActivityPub actors and
	 * followed AT Protocol identities. Its timeline is the home timeline
	 * narrowed to members: remote content still requires a currently
	 * accepted or active follow, so unfollowing removes it here too. It
	 * merges member posts and boosts, applies the same mute/block and
	 * visibility rules as the home timeline, and filters replies according
	 * to the list's `replies_policy`.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listTimeline(
		string $userId,
		string $listId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$list = $this->ownedList($userId, $listId);
		[$before, $after] = $this->listCursor($userId, $maxId, $sinceId ?? $minId);

		$preference = $this->support->feedPreference($userId);
		$entries = FeedDisplayFilter::entries(
			$this->listEntries($list, $userId, $this->support->clamp($limit), $before, $after),
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		return $this->listStatuses($entries, $userId);
	}

	private function requireLists(): AccountListService
	{
		if ($this->lists === null) {
			throw new MastodonRequestException(
				503,
				'lists_not_configured',
				'List storage is not configured.',
			);
		}

		return $this->lists;
	}

	private function ownedList(string $userId, string $listId): AccountList
	{
		try {
			return $this->requireLists()->find($userId, $listId);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function listEntity(AccountList $list): array
	{
		return $list->toArray();
	}

	/**
	 * @return list<TimelineEntry>
	 */
	private function listEntries(
		AccountList $list,
		string $viewerId,
		int $limit,
		?DateTimeImmutable $before,
		?DateTimeImmutable $after,
	): array {
		$members = $this->requireLists()->memberIds($viewerId, $list->id);
		if ($members === []) {
			return [];
		}

		$memberSet = array_fill_keys($members, true);
		$muted = array_fill_keys($this->mutes?->actorIds($viewerId) ?? [], true);
		$blocked = array_fill_keys($this->relationships?->blockedAccountIds($viewerId) ?? [], true);
		$following = $this->relationships === null
			? []
			: array_fill_keys($this->relationships->localFollowingUserIds($viewerId), true);
		$scan = max(100, $limit * 4);
		$entries = [];
		$parents = [];
		$remoteParents = [];

		foreach ($this->posts->timelineForAuthors($members, $scan, $before) as $post) {
			if ($post->visibility === Visibility::Direct
				|| ($post->visibility === Visibility::Followers && !isset($following[$post->authorId]))
			) {
				continue;
			}

			if (isset($muted[$post->authorId]) || isset($blocked[$post->authorId])) {
				continue;
			}

			if (!$this->includeListReply($post, $list, $viewerId, $memberSet, $following, $parents)) {
				continue;
			}

			if ($after !== null && $post->publishedAt <= $after) {
				continue;
			}

			$entries[] = TimelineEntry::fromPost($post);
		}

		foreach ($this->boosts?->timelineForUsers($members, $scan, $before) ?? [] as $boost) {
			$post = $this->posts->find($boost->postId);
			if ($post === null || $post->isDeleted() || !$post->visibility->isPubliclyVisible()) {
				continue;
			}

			if (isset($muted[$boost->userId]) || isset($blocked[$boost->userId])) {
				continue;
			}

			if (isset($muted[$post->authorId]) || isset($blocked[$post->authorId])) {
				continue;
			}

			if (!$this->includeListReply($post, $list, $viewerId, $memberSet, $following, $parents)) {
				continue;
			}

			if ($after !== null && $boost->createdAt <= $after) {
				continue;
			}

			$entries[] = new TimelineEntry(
				id: $boost->id,
				authorId: $boost->userId,
				objectId: $post->id,
				objectAuthorId: $post->authorId,
				content: $post->content,
				contentWarning: $post->contentWarning,
				publishedAt: $boost->createdAt,
				visibility: $post->visibility,
				boostedBy: $boost->userId,
				language: $post->language,
			);
		}

		// Remote members contribute only while the owner still follows them:
		// the follow edge is the same gate the home timeline applies, so an
		// unfollow removes the actor's content here without deleting the
		// membership row.
		$remoteMembers = $this->followedRemoteMembers($members, $viewerId);
		if ($remoteMembers !== [] && $this->remotePosts !== null) {
			foreach ($this->remotePosts->timelineForActors($remoteMembers, $scan, $before) as $remote) {
				if (!$this->includeRemoteListEntry($remote, $viewerId, $muted)) {
					continue;
				}

				if (!$this->includeRemoteListReply(
					$remote,
					$list,
					$viewerId,
					$memberSet,
					$following,
					$remoteParents,
				)) {
					continue;
				}

				if ($after !== null && $remote->publishedAt <= $after) {
					continue;
				}

				$entries[] = new TimelineEntry(
					id: $remote->activityId,
					authorId: $remote->actorId,
					objectId: $remote->objectId,
					objectAuthorId: $remote->objectAuthorId,
					content: $remote->content,
					contentWarning: $remote->contentWarning,
					publishedAt: $remote->publishedAt,
					boostedBy: $remote->isBoost() ? $remote->actorId : null,
					inReplyToId: $remote->inReplyToId,
					source: 'remote',
					language: $remote->metadata?->language,
				);
			}
		}

		usort($entries, static function (TimelineEntry $a, TimelineEntry $b): int {
			$byTime = $b->publishedAt <=> $a->publishedAt;

			return $byTime !== 0 ? $byTime : strcmp($b->id, $a->id);
		});

		return array_slice($entries, 0, max(1, $limit));
	}

	/**
	 * @param array<string, bool>       $members
	 * @param array<string, bool>       $following
	 * @param array<string, Post|null>  $parents
	 */
	private function includeListReply(
		Post $post,
		AccountList $list,
		string $viewerId,
		array $members,
		array $following,
		array &$parents,
	): bool {
		if ($post->inReplyToId === null) {
			return true;
		}

		if ($list->repliesPolicy === ListRepliesPolicy::None) {
			return false;
		}

		if (!array_key_exists($post->inReplyToId, $parents)) {
			$parents[$post->inReplyToId] = $this->posts->find($post->inReplyToId);
		}

		$parent = $parents[$post->inReplyToId];
		if ($parent === null || $parent->isDeleted()) {
			return false;
		}

		return match ($list->repliesPolicy) {
			ListRepliesPolicy::Members => isset($members[$parent->authorId]),
			ListRepliesPolicy::Followed => $parent->authorId === $viewerId
				|| isset($following[$parent->authorId]),
			ListRepliesPolicy::None => false,
		};
	}

	/**
	 * The members whose remote content may appear: remote-shaped ids the
	 * viewer still follows. Local ids and unknown strings never qualify.
	 *
	 * @param list<string> $members
	 *
	 * @return list<string>
	 */
	private function followedRemoteMembers(array $members, string $viewerId): array
	{
		$remote = [];
		foreach ($members as $member) {
			if ($this->localActors?->has($member) === true) {
				continue;
			}

			if (!$this->support->isRemoteActorId($member) && !AtprotoIdentifiers::isDid($member)) {
				continue;
			}

			if ($this->viewerFollowsRemoteActor($viewerId, $member)) {
				$remote[] = $member;
			}
		}

		return $remote;
	}

	/**
	 * Whether the viewer has an accepted ActivityPub follow or an active
	 * AT Protocol follow of the actor. Pending and rejected edges do not
	 * expose content, matching the home timeline's remote gate.
	 */
	private function viewerFollowsRemoteActor(string $viewerId, string $actorId): bool
	{
		$follow = $this->followingRepository?->find($viewerId, $actorId);
		if ($follow !== null && $follow->state === FollowState::Accepted) {
			return true;
		}

		if (AtprotoIdentifiers::isDid($actorId)) {
			$follow = $this->atprotoFollows?->findForSubject($viewerId, $actorId);

			return $follow !== null && $follow->state === AtprotoFollow::ACTIVE;
		}

		return false;
	}

	/**
	 * The remote half of the list timeline applies the same per-viewer read
	 * rule as {@see RemotePostAccess}: direct content is refused, public and
	 * unlisted content is open, and followers-only or unknown audiences need
	 * a follow of the content author. Mutes and blocks in either direction
	 * hide the entry, including a boost of a blocked author's object. The
	 * block check reads the raw actor repositories because the relationship
	 * projection only names local accounts.
	 *
	 * @param array<string, bool> $muted
	 */
	private function includeRemoteListEntry(
		RemotePost $post,
		string $viewerId,
		array $muted,
	): bool {
		if ($post->deletedAt !== null || $post->audience === Visibility::Direct) {
			return false;
		}

		$authorId = $post->objectAuthorId ?? $post->actorId;
		if (isset($muted[$post->actorId]) || isset($muted[$authorId])) {
			return false;
		}

		foreach ([$post->actorId, $authorId] as $actorId) {
			if ($this->blocks?->findByActor($viewerId, $actorId) !== null
				|| $this->inboundBlocks?->isBlocked($viewerId, $actorId) === true
			) {
				return false;
			}
		}

		if ($post->audience === Visibility::Public || $post->audience === Visibility::Unlisted) {
			return true;
		}

		return $this->viewerFollowsRemoteActor($viewerId, $authorId);
	}

	/**
	 * The replies policy for a remote entry. The parent is resolved from the
	 * stored remote posts; an unresolvable parent fails closed, exactly like
	 * a deleted local parent.
	 *
	 * @param array<string, bool>            $members
	 * @param array<string, bool>            $following
	 * @param array<string, RemotePost|null> $remoteParents
	 */
	private function includeRemoteListReply(
		RemotePost $post,
		AccountList $list,
		string $viewerId,
		array $members,
		array $following,
		array &$remoteParents,
	): bool {
		if ($post->inReplyToId === null) {
			return true;
		}

		if ($list->repliesPolicy === ListRepliesPolicy::None) {
			return false;
		}

		if (!array_key_exists($post->inReplyToId, $remoteParents)) {
			$remoteParents[$post->inReplyToId] = $this->remotePosts?->findPostByObjectId($post->inReplyToId);
		}

		$parent = $remoteParents[$post->inReplyToId];
		if ($parent === null || $parent->deletedAt !== null) {
			return false;
		}

		$parentAuthor = $parent->objectAuthorId ?? $parent->actorId;

		return match ($list->repliesPolicy) {
			ListRepliesPolicy::Members => isset($members[$parentAuthor]),
			ListRepliesPolicy::Followed => $parentAuthor === $viewerId
				|| isset($following[$parentAuthor])
				|| $this->viewerFollowsRemoteActor($viewerId, $parentAuthor),
			ListRepliesPolicy::None => false,
		};
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return list<array<string, mixed>>
	 */
	private function listStatuses(array $entries, string $viewerId): array
	{
		// Classify the page first so every cached remote object is projected
		// in one batched hydration pass. Local and remote rows are pre-loaded
		// in bounded batches too (see homeTimeline() for the rationale).
		$jobs = [];
		$remoteToProject = [];
		$entryIds = array_map(static fn (TimelineEntry $entry): string => $entry->id, $entries);
		$remotePosts = $this->remotePosts;
		$remoteById = $remotePosts?->findByActivityIds($entryIds) ?? [];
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
		// Non-empty ids can only come from $remoteById rows, which exist only
		// when $remotePosts was set above.
		$remoteBoostObjects = $remoteBoostObjectIds === []
			? []
			: $remotePosts->findPostsByObjectIds($remoteBoostObjectIds);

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
			} else {
				$localPost = $localById[$entry->id] ?? null;
				if ($localPost !== null && !$localPost->isDeleted()) {
					$jobs[] = ['local' => $localPost];
					continue;
				}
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
			: $this->presenter->remoteStatuses(array_values($remoteToProject), $viewerId);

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
			foreach ($this->presenter->statuses(array_values($localToPresent), $viewerId, filterAiHidden: false) as $presented) {
				$localStatuses[(string) $presented['id']] = $presented;
			}
		}
		$boostStatuses = $boostPairs === [] ? [] : $this->presenter->boostStatuses($boostPairs, $viewerId);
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
				$statuses[] = $boostStatuses[$boost->id] ?? $this->presenter->boostStatus($boost, $post, $viewerId);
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
						$this->support->withRemotePoll($original, $object, $viewerId),
						$remoteBoostAccounts[$remote->actorId] ?? null,
					);
				}
				continue;
			}

			$remote = $job['remote'];
			$status = $remoteStatuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$statuses[] = $this->support->withRemotePoll($status, $remote, $viewerId);
			}
		}

		return $statuses;
	}

	/**
	 * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable}
	 */
	private function listCursor(string $userId, ?string $maxId, ?string $sinceId): array
	{
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		return [
			$maxId === null || $maxId === '' ? null : $this->listCursorPoint($userId, $maxId),
			$sinceId === null || $sinceId === '' ? null : $this->listCursorPoint($userId, $sinceId),
		];
	}

	private function listCursorPoint(string $userId, string $id): DateTimeImmutable
	{
		$post = $this->posts->find($id);
		if ($post !== null && !$post->isDeleted()) {
			return $post->publishedAt;
		}

		$boost = $this->boosts?->find($id);
		if ($boost !== null) {
			return $boost->createdAt;
		}

		// A remote cursor must name content the viewer can still see: an
		// unfollowed actor's stored rows are not valid pagination points.
		$remote = $this->remotePosts?->findByActivityId($id)
			?? $this->remotePosts?->findPostByObjectId($id);
		if ($remote !== null && $remote->deletedAt === null
			&& $this->viewerFollowsRemoteActor($userId, $remote->actorId)
		) {
			return $remote->publishedAt;
		}

		throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
	}

}
