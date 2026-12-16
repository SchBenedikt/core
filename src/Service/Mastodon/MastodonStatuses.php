<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\PostAccessDeniedException;
use AlohaSocial\Core\Domain\Post\PostConflictException;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Service\BoostService;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\FavouriteBookmarkService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\PostHeldException;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\UpdatePost;
use DateTimeImmutable;

/**
 * Status endpoints of the Mastodon compatibility API: single-status
 * reads, context, engagement membership, reblog/favourite/bookmark
 * writes and status CRUD. Extracted verbatim from MastodonService;
 * shared plumbing (visibility, remote status presentation, reactions)
 * resolves through MastodonSupport and poll input parsing through
 * MastodonPolls.
 */

final class MastodonStatuses
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly MastodonPolls $pollsEndpoint,
		private readonly PostRepository $posts,
		private readonly PostService $postService,
		private readonly MastodonPresenter $presenter,
		private readonly ?BoostRepository $boosts,
		private readonly ?FavouriteRepository $favourites,
		private readonly ?BookmarkRepository $bookmarks,
		private readonly ?BoostService $boostService,
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?ReactionRepository $reactionStore,
		private readonly FavouriteBookmarkService $favouriteBookmarks,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function status(string $postId, ?string $viewerId): array
	{
		$this->support->requireEnabled();
		if ($this->support->isRemoteObjectTarget($postId)) {
			if ($viewerId === null) {
				throw new MastodonRequestException(404, 'not_found', 'Status not found.');
			}

			$post = $this->support->remotePost($viewerId, $postId);
			$this->support->requireAiVisible($post, $viewerId);
			$interaction = $this->support->requireReactionService()->remoteInteractionsFor($viewerId, $post);

			return $this->support->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $viewerId);
		}

		$boost = $this->boosts?->find($postId);
		if ($boost !== null) {
			$post = $this->support->visiblePost($boost->postId, $viewerId);
			$this->support->requireAiVisible($post, $viewerId);

			return $this->presenter->boostStatus($boost, $post, $viewerId);
		}

		$post = $this->support->visiblePost($postId, $viewerId);
		$this->support->requireAiVisible($post, $viewerId);

		return $this->presenter->status($post, $viewerId);
	}

	/**
	 * Both statuses and their direct replies, visible to the caller.
	 *
	 * The parent chain stops at the first post the viewer cannot see, so a
	 * public reply does not disclose a private ancestor. The descendant walk
	 * uses the same visibility check and a hard bound, so a long thread cannot
	 * turn one request into an unbounded traversal.
	 *
	 * @return array{ancestors: list<array<string, mixed>>, descendants: list<array<string, mixed>>}
	 */
	public function context(string $postId, ?string $viewerId): array
	{
		$this->support->requireEnabled();
		$post = $this->support->visiblePost($postId, $viewerId);
		$this->support->requireAiVisible($post, $viewerId);

		$ancestors = [];
		$parentId = $post->inReplyToId;
		$seen = [$post->id => true];
		while ($parentId !== null && count($ancestors) < 20 && !isset($seen[$parentId])) {
			$parent = $this->posts->find($parentId);
			if ($parent === null || $parent->isDeleted()) {
				break;
			}

			try {
				$parent = $this->support->visiblePost($parentId, $viewerId);
			} catch (MastodonRequestException) {
				break;
			}

			$seen[$parentId] = true;
			array_unshift($ancestors, $parent);
			$parentId = $parent->inReplyToId;
		}

		$descendants = [];
		$queue = [$post->id];
		while ($queue !== [] && count($descendants) < 40) {
			$parentId = array_shift($queue);
			foreach (array_reverse($this->posts->repliesTo($parentId, 40)) as $reply) {
				if (isset($seen[$reply->id])) {
					continue;
				}

				try {
					$reply = $this->support->visiblePost($reply->id, $viewerId);
				} catch (MastodonRequestException) {
					continue;
				}

				$seen[$reply->id] = true;
				$descendants[] = $reply;
				$queue[] = $reply->id;
				if (count($descendants) >= 40) {
					break;
				}
			}
		}

		return [
			'ancestors' => $this->presenter->statuses($ancestors, $viewerId),
			'descendants' => $this->presenter->statuses($descendants, $viewerId),
		];
	}

	/**
	 * `GET /statuses/{id}/rebloggers`: the accounts that boosted a visible
	 * local status — local boosters plus remote actors whose stored Announce
	 * names this post. Boosts are public by nature (they are federated
	 * activities), so no extra audience check applies beyond the status's own
	 * visibility. Newest first, capped like every bounded collection.
	 *
	 * @return list<array<string, mixed>>
	 */
		public function statusRebloggers(
		string $postId,
		?string $viewerId,
		int $limit,
		?string $maxId = null,
		?string $sinceId = null,
		?string $minId = null,
	): array {
		$this->support->requireEnabled();
		$post = $this->support->visiblePost($postId, $viewerId);

		$boosts = $this->boosts?->forPost($post->id) ?? [];
		$localAccounts = $this->presenter->accountsForUsers(array_map(
			static fn ($boost): string => $boost->userId,
			$boosts,
		));

		$entries = [];
		foreach ($boosts as $boost) {
			$entries[] = [
				'account' => $localAccounts[$boost->userId] ?? $this->presenter->account($boost->userId),
				'at' => $boost->createdAt,
			];
		}

		$objectId = $this->support->baseUrl() . '/api/v1/posts/' . $post->id;
		$remotes = $this->remotePosts?->boostsForObject($objectId) ?? [];
		$remoteAccounts = $this->presenter->actorAccountsFor(array_map(
			static fn ($remote): string => $remote->actorId,
			$remotes,
		));
		foreach ($remotes as $remote) {
			$entries[] = [
				'account' => $remoteAccounts[$remote->actorId] ?? $this->presenter->actorAccount($remote->actorId),
				'at' => $remote->publishedAt,
			];
		}

		usort($entries, static fn (array $a, array $b): int => $b['at'] <=> $a['at'] ?: strcmp((string) $b['account']['id'], (string) $a['account']['id']));

		$accounts = [];
		foreach ($entries as $entry) {
			$id = (string) $entry['account']['id'];
			if (!isset($accounts[$id])) {
				$accounts[$id] = $entry['account'];
			}
		}
		$accounts = array_values($accounts);

		return $this->support->engagementPage($accounts, $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * `GET /statuses/{id}/favourited_by`: the accounts that liked a visible
	 * local status — local favourites plus remote actors whose stored inbound
	 * Like names this post. Newest first, deduplicated by account and capped
	 * like every bounded collection; only observed engagement is listed.
	 *
	 * @return list<array<string, mixed>>
	 */
		public function statusFavouriters(
		string $postId,
		?string $viewerId,
		int $limit,
		?string $maxId = null,
		?string $sinceId = null,
		?string $minId = null,
	): array {
		$this->support->requireEnabled();
		$post = $this->support->visiblePost($postId, $viewerId);
		// Scan past the page: cursors are account ids, and a page may need
		// entries past the first merged chunk when a cursor skips ahead.
		$cap = max(100, $this->support->clamp($limit) * 4);

		$favourites = $this->favourites?->forPost($post->id, $cap) ?? [];
		$localAccounts = $this->presenter->accountsForUsers(array_map(
			static fn ($favourite): string => $favourite->userId,
			$favourites,
		));

		$entries = [];
		foreach ($favourites as $favourite) {
			$entries[] = [
				'account' => $localAccounts[$favourite->userId] ?? $this->presenter->account($favourite->userId),
				'at' => $favourite->createdAt,
			];
		}

		$reactions = $this->reactionStore?->likesForPost($post->id, $cap) ?? [];
		$remoteAccounts = $this->presenter->actorAccountsFor(array_map(
			static fn ($reaction): string => $reaction->subjectId,
			$reactions,
		));
		foreach ($reactions as $reaction) {
			$entries[] = [
				'account' => $remoteAccounts[$reaction->subjectId] ?? $this->presenter->actorAccount($reaction->subjectId),
				'at' => $reaction->createdAt,
			];
		}

		usort($entries, static fn (array $a, array $b): int => $b['at'] <=> $a['at'] ?: strcmp((string) $b['account']['id'], (string) $a['account']['id']));

		$accounts = [];
		foreach ($entries as $entry) {
			$id = (string) $entry['account']['id'];
			if (!isset($accounts[$id])) {
				$accounts[$id] = $entry['account'];
			}
		}

		return $this->support->engagementPage(array_values($accounts), $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * Reblogs a visible local status; a repeat is idempotent.
	 *
	 * @return array<string, mixed>
	 */
	public function reblogStatus(string $userId, string $postId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->support->isRemoteObjectTarget($postId)) {
			$post = $this->support->remotePost($userId, $postId);
			try {
				$interaction = $this->support->requireReactionService()->boostRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->support->mapRemoteReactionException($exception);
			}

			return $this->support->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->support->visiblePost($postId, $userId);

		try {
			$result = $this->requireBoostService()->boost($userId, $post->id);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}

		return $this->presenter->boostStatus($result->boost, $post, $userId);
	}

	/**
	 * Removes the caller's reblog; an absent reblog is a successful no-op.
	 *
	 * @return array<string, mixed>
	 */
	public function unreblogStatus(string $userId, string $postId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->support->isRemoteObjectTarget($postId)) {
			$post = $this->support->remotePost($userId, $postId);
			try {
				$interaction = $this->support->requireReactionService()->unboostRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->support->mapRemoteReactionException($exception);
			}

			return $this->support->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->support->visiblePost($postId, $userId);
		$this->requireBoostService()->unboost($userId, $post->id);

		return $this->presenter->status($post, $userId);
	}

	/**
	 * @param list<string>                                   $mediaIds
	 * @param array<string, mixed>|null                    $poll the raw Mastodon `poll` parameter
	 * @param list<string>                                   $recipientIds
	 *
	 * @return array<string, mixed>
	 */
	public function createStatus(
		string $userId,
		string $content,
		Visibility $visibility,
		?string $spoilerText,
		array $mediaIds,
		?string $idempotencyKey,
		?array $poll = null,
		?string $inReplyToId = null,
		array $recipientIds = [],
		?string $quotedStatusId = null,
		?string $language = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		$pollModel = $poll === null ? null : $this->pollsEndpoint->pollFromInput($poll);
		$postId = $idempotencyKey === null
			? null
			: 'mastodon-' . substr(hash('sha256', $userId . "\0" . $idempotencyKey), 0, 32);
		$command = new CreatePost(
			authorId: $userId,
			content: $content,
			visibility: $visibility,
			contentWarning: $spoilerText,
			attachmentIds: $mediaIds,
			postId: $postId,
			poll: $pollModel,
			inReplyToId: $inReplyToId,
			recipientIds: $recipientIds,
			quotedPostId: $quotedStatusId,
			language: $language,
		);

		try {
			$post = $this->postService->create($command);
		} catch (PostHeldException $exception) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'This status is waiting for moderator review.',
			);
		} catch (DatabaseException $exception) {
			// A repeated idempotency key maps to the same deterministic post id.
			// The row already exists, so return it instead of inserting a
			// duplicate; a real storage failure still propagates.
			if ($postId === null) {
				throw $exception;
			}

			$existing = $this->posts->find($postId);
			if ($existing === null) {
				throw $exception;
			}

			if ($existing->isDeleted()) {
				throw new MastodonRequestException(404, 'not_found', 'Status not found.');
			}

			if (!$command->matchesPost(
				$existing,
				$this->postService->quoteObjectIdOf($quotedStatusId),
			)) {
				throw new MastodonRequestException(
					409,
					'idempotency_conflict',
					'This Idempotency-Key was already used for a different status.',
				);
			}

			$post = $existing;
		}

		return $this->presenter->status($post, $userId);
	}

	public function deleteStatus(string $userId, string $postId): void
	{
		$this->support->requireEnabled();

		try {
			$this->postService->delete($userId, $postId);
		} catch (PostNotFoundException|PostAccessDeniedException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
	}

	/**
	 * Edits one of the caller's statuses.
	 *
	 * Mastodon treats an edit of a status the caller cannot see as "not
	 * found", so a foreign post and a missing one share the 404. The audience
	 * is not part of a Mastodon edit; only the neutral PATCH route narrows it.
	 *
	 * @param list<string>|null $mediaIds
	 *
	 * @return array<string, mixed>
	 */
	public function updateStatus(
		string $userId,
		string $postId,
		string $content,
		bool $spoilerProvided,
		?string $spoilerText,
		?array $mediaIds,
		?string $language = null,
		bool $languageProvided = false,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		try {
			$post = $this->postService->edit($userId, $postId, new UpdatePost(
				content: $content,
				contentWarning: $spoilerText,
				contentWarningProvided: $spoilerProvided,
				attachmentIds: $mediaIds,
				language: $language,
				languageProvided: $languageProvided,
			));
		} catch (PostNotFoundException|PostAccessDeniedException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		} catch (PostConflictException) {
			throw new MastodonRequestException(409, 'conflict', 'The status was edited concurrently.');
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Adds the caller's favourite to a visible local status.
	 *
	 * The repository's (user, post) key makes a repeat idempotent; a race is
	 * resolved by re-reading the winner instead of returning a storage error.
	 *
	 * @return array<string, mixed>
	 */
	public function favouriteStatus(string $userId, string $postId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->support->isRemoteObjectTarget($postId)) {
			$post = $this->support->remotePost($userId, $postId);
			try {
				$interaction = $this->support->requireReactionService()->likeRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->support->mapRemoteReactionException($exception);
			}

			return $this->support->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->support->visiblePost($postId, $userId);

		try {
			$this->favouriteBookmarks->favourite($userId, $post->id);
		} catch (ConfigurationException) {
			throw new MastodonRequestException(503, 'favourites_not_configured', 'Favourite storage is not configured.');
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Removes the caller's favourite from a visible local status.
	 *
	 * Removing an absent favourite is a successful no-op, matching Mastodon's
	 * idempotent unfavourite semantics.
	 *
	 * @return array<string, mixed>
	 */
	public function unfavouriteStatus(string $userId, string $postId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->support->isRemoteObjectTarget($postId)) {
			$post = $this->support->remotePost($userId, $postId);
			try {
				$interaction = $this->support->requireReactionService()->unlikeRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->support->mapRemoteReactionException($exception);
			}

			return $this->support->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->support->visiblePost($postId, $userId);

		try {
			$this->favouriteBookmarks->unfavourite($userId, $post->id);
		} catch (ConfigurationException) {
			throw new MastodonRequestException(503, 'favourites_not_configured', 'Favourite storage is not configured.');
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Adds a private bookmark for the caller.
	 *
	 * Bookmarks are not reactions: they have no public count and never create
	 * a notification. A repeated call is idempotent through the (user, post)
	 * key and returns the current status projection.
	 *
	 * @return array<string, mixed>
	 */
	public function bookmarkStatus(string $userId, string $postId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		$post = $this->support->visiblePost($postId, $userId);

		try {
			$this->favouriteBookmarks->bookmark($userId, $post->id);
		} catch (ConfigurationException) {
			throw new MastodonRequestException(503, 'bookmarks_not_configured', 'Bookmark storage is not configured.');
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Removes the caller's bookmark; an absent bookmark is a successful no-op.
	 *
	 * @return array<string, mixed>
	 */
	public function unbookmarkStatus(string $userId, string $postId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		$post = $this->support->visiblePost($postId, $userId);

		try {
			$this->favouriteBookmarks->unbookmark($userId, $post->id);
		} catch (ConfigurationException) {
			throw new MastodonRequestException(503, 'bookmarks_not_configured', 'Bookmark storage is not configured.');
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * The caller's private bookmark timeline, newest first.
	 *
	 * Statuses that are no longer visible or were soft-deleted are omitted.
	 * The cursor is a status id that must belong to this caller's bookmarks,
	 * so it cannot be used to probe another account's private list.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function bookmarks(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$bookmarks = $this->requireBookmarks();

		[$before, $beforePostId, $after, $afterPostId] = $this->bookmarkCursor(
			$bookmarks,
			$userId,
			$maxId,
			$sinceId ?? $minId,
		);

		$bookmarkRows = $bookmarks->forUser(
			$userId,
			$this->support->clamp($limit),
			$before,
			$beforePostId,
			$after,
			$afterPostId,
		);
		$byId = $this->posts->findMany(array_map(
			static fn (Bookmark $bookmark): string => $bookmark->postId,
			$bookmarkRows,
		));
		$candidates = [];
		foreach ($bookmarkRows as $bookmark) {
			$post = $byId[$bookmark->postId] ?? null;
			if ($post !== null) {
				$candidates[] = $post;
			}
		}
		$posts = $this->postService->visiblePosts($candidates, $userId);

		return $this->presenter->statuses($posts, $userId);
	}

	private function requireBoostService(): BoostService
	{
		if ($this->boostService === null) {
			throw new MastodonRequestException(
				503,
				'boosts_not_configured',
				'Boost storage is not configured.',
			);
		}

		return $this->boostService;
	}

	private function requireBookmarks(): BookmarkRepository
	{
		if ($this->bookmarks === null) {
			throw new MastodonRequestException(
				503,
				'bookmarks_not_configured',
				'Bookmark storage is not configured.',
			);
		}

		return $this->bookmarks;
	}

	/**
	 * Resolves one status-id cursor to the caller's bookmark timestamp.
	 *
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function bookmarkCursor(
		BookmarkRepository $bookmarks,
		string $userId,
		?string $maxId,
		?string $sinceId,
	): array {
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforePostId = null;
		if ($maxId !== null && $maxId !== '') {
			$bookmark = $this->bookmarkCursorBookmark($bookmarks, $userId, $maxId);
			$before = $bookmark->createdAt;
			$beforePostId = $bookmark->postId;
		}

		$after = null;
		$afterPostId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$bookmark = $this->bookmarkCursorBookmark($bookmarks, $userId, $sinceId);
			$after = $bookmark->createdAt;
			$afterPostId = $bookmark->postId;
		}

		return [$before, $beforePostId, $after, $afterPostId];
	}

	private function bookmarkCursorBookmark(
		BookmarkRepository $bookmarks,
		string $userId,
		string $postId,
	): Bookmark {
		$bookmark = $bookmarks->find($userId, $postId);
		if ($bookmark === null) {
			throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
		}

		return $bookmark;
	}

}
