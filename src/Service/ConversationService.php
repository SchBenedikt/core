<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Conversation\Conversation;
use AlohaSocial\Core\Domain\Conversation\ConversationDetail;
use AlohaSocial\Core\Domain\Conversation\ConversationMarker;
use AlohaSocial\Core\Domain\Conversation\ConversationMarkerRepository;
use AlohaSocial\Core\Domain\Conversation\ConversationPage;
use AlohaSocial\Core\Domain\Notification\ConversationMuteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Per-account thread roots, unread state, dismiss-until-new-message behavior
 * and the owner-scoped conversation projection.
 *
 * A conversation is derived, never stored: it is the chain of direct posts
 * hanging off one root, and its id is that root's post id, so the id survives
 * replies. Participants come only from authors and explicit recipients of the
 * thread's messages — public mentions never make somebody a party. Reads go
 * through the same visibility predicate as the direct timeline, so a thread
 * can never show the account a message its timeline would hide.
 */
final class ConversationService
{
	private const MAX_ROOT_DEPTH = 256;

	/**
	 * Bounds on the direct-timeline scan behind the list and the unread count.
	 * A page needs at most `limit` roots; the scan may walk past messages of
	 * already-collected threads before it meets the next one.
	 */
	private const SCAN_BATCH = 200;
	private const MAX_SCAN_POSTS = 2000;

	/** Bounds on the per-thread walk used for participants, unread and detail. */
	private const MAX_THREAD_MESSAGES = 500;
	private const THREAD_PAGE = 200;

	/** Mastodon caps the unread-conversation badge at 99. */
	public const UNREAD_COUNT_CAP = 99;

	/** @var array<string, string> */
	private array $rootCache = [];

	public function __construct(
		private readonly PostService $postService,
		private readonly PostRepository $posts,
		private readonly ConversationMarkerRepository $markers,
		private readonly ?ConversationMuteRepository $conversationMutes = null,
	) {
	}

	/**
	 * The private state attached to each live direct post in a timeline page.
	 *
	 * @param list<Post> $posts
	 * @return array<string, array{conversation_id:string, unread:bool, dismissed:bool}>
	 */
	public function metadata(string $userId, array $posts): array
	{
		$result = [];
		$markers = [];
		foreach ($posts as $post) {
			if ($post->visibility !== Visibility::Direct) {
				continue;
			}
			$rootId = $this->rootId($post);
			if (!array_key_exists($rootId, $markers)) {
				$markers[$rootId] = $this->markers->find($userId, $rootId);
			}
			$marker = $markers[$rootId];
			$read = $marker !== null && $this->isAtOrBefore(
				$post,
				$marker->readThroughAt,
				$marker->readThroughPostId,
			);
			$dismissed = $marker !== null && $this->isAtOrBefore(
				$post,
				$marker->dismissedThroughAt,
				$marker->dismissedThroughPostId,
			);
			$result[$post->id] = [
				'conversation_id' => $rootId,
				'unread' => $post->authorId !== $userId && !$read,
				'dismissed' => $dismissed,
			];
		}

		return $result;
	}

	/**
	 * One page of the account's conversations, newest message first.
	 *
	 * Dismissed threads are omitted: dismissal is the local "remove from the
	 * list" state, and a newer message makes the thread visible again. The
	 * page can come back shorter than `limit` for the same reason.
	 *
	 * @throws InvalidCursorException
	 */
	public function page(
		string $userId,
		int $limit,
		?string $before = null,
		?string $beforeId = null,
		?string $after = null,
		?string $afterId = null,
	): ConversationPage {
		$scan = $this->scanRoots(
			$userId,
			$limit,
			$this->cursor($before, $beforeId),
			$this->cursor($after, $afterId),
		);

		$conversations = [];
		foreach (array_keys($scan['roots']) as $rootId) {
			$conversation = $this->summarize($userId, $rootId);
			if ($conversation === null || $conversation->dismissed) {
				continue;
			}
			$conversations[] = $conversation;
		}

		return new ConversationPage($conversations, $scan['cursorPost'], $scan['hasMore']);
	}

	/**
	 * How many conversations hold a message the account has not read.
	 *
	 * Capped at {@see UNREAD_COUNT_CAP}; the scan behind it is bounded, so a
	 * pathological inbox reports a lower bound rather than scanning forever.
	 */
	public function unreadCount(string $userId): int
	{
		$scan = $this->scanRoots($userId, null, null);
		$count = 0;
		foreach (array_keys($scan['roots']) as $rootId) {
			$conversation = $this->summarize($userId, $rootId);
			if ($conversation !== null && $conversation->unread && !$conversation->dismissed
				&& ++$count >= self::UNREAD_COUNT_CAP
			) {
				return self::UNREAD_COUNT_CAP;
			}
		}

		return $count;
	}

	/**
	 * Marks every unread conversation read through its newest message.
	 *
	 * @return int how many conversations were unread
	 */
	public function markAllRead(string $userId): int
	{
		$scan = $this->scanRoots($userId, null, null);
		$count = 0;
		foreach (array_keys($scan['roots']) as $rootId) {
			$conversation = $this->summarize($userId, $rootId);
			if ($conversation === null || !$conversation->unread) {
				continue;
			}
			$this->advance($userId, $rootId, $conversation->lastMessage, true);
			$count++;
		}

		return $count;
	}

	/**
	 * Marks a visible direct post and all earlier messages in its thread as read.
	 */
	public function markRead(string $userId, string $postId): string
	{
		return $this->markThrough($userId, $postId, true);
	}

	/**
	 * Marks a conversation read through its newest visible message.
	 *
	 * This is the "open the thread" write the compatible API exposes: the
	 * conversation id names the root, and reading it means everything in it.
	 *
	 * @throws PostNotFoundException
	 */
	public function markReadLatest(string $userId, string $postId): Conversation
	{
		$rootId = $this->resolveRoot($userId, $postId);
		$messages = $this->threadMessages($userId, $rootId);
		$through = $messages[0] ?? null;
		if ($through !== null) {
			$this->advance($userId, $rootId, $through, true);
		}

		$conversation = $this->summarize($userId, $rootId);
		if ($conversation === null) {
			throw new PostNotFoundException($postId);
		}

		return $conversation;
	}

	/**
	 * Hide the thread through this message; a later reply makes it visible again.
	 */
	public function dismiss(string $userId, string $postId): string
	{
		return $this->markThrough($userId, $postId, false);
	}

	/**
	 * The local "delete conversation" write: dismiss the thread through its
	 * newest visible message. No message is deleted — a later reply brings
	 * the conversation back, matching the compatible contract.
	 *
	 * @throws PostNotFoundException
	 */
	public function delete(string $userId, string $postId): string
	{
		$rootId = $this->resolveRoot($userId, $postId);
		$messages = $this->threadMessages($userId, $rootId);
		$through = $messages[0] ?? null;
		if ($through !== null) {
			$this->advance($userId, $rootId, $through, false);
		} else {
			// Every message is hidden from listings (e.g. archived); still move
			// the watermark through the addressed post so the thread stays gone.
			$this->markThrough($userId, $postId, false);
		}

		return $rootId;
	}

	/**
	 * One conversation with a page of its visible messages, newest first.
	 *
	 * @throws PostNotFoundException
	 * @throws InvalidCursorException
	 */
	public function thread(
		string $userId,
		string $postId,
		int $limit,
		?string $before = null,
		?string $beforeId = null,
	): ConversationDetail {
		$rootId = $this->resolveRoot($userId, $postId);
		$cursor = $this->cursor($before, $beforeId);
		$conversation = $this->summarize($userId, $rootId);
		if ($conversation === null) {
			throw new PostNotFoundException($postId);
		}

		$eligible = [];
		foreach ($this->threadMessages($userId, $rootId) as $message) {
			if ($cursor !== null && !$this->isBeforeCursor($message, $cursor)) {
				continue;
			}
			$eligible[] = $message;
		}

		$hasMore = count($eligible) > $limit;
		$messages = array_slice($eligible, 0, $limit);

		return new ConversationDetail(
			$conversation,
			$messages,
			$hasMore ? $messages[array_key_last($messages)] : null,
			$hasMore,
		);
	}

	/**
	 * The thread root for a post the account may read, or a refusal.
	 *
	 * @throws PostNotFoundException
	 */
	private function resolveRoot(string $userId, string $postId): string
	{
		$post = $this->postService->getVisible($postId, $userId);
		if ($post->visibility !== Visibility::Direct) {
			throw new PostNotFoundException($postId);
		}

		return $this->rootId($post);
	}

	private function markThrough(string $userId, string $postId, bool $read): string
	{
		$post = $this->postService->getVisible($postId, $userId);
		if ($post->visibility !== Visibility::Direct) {
			throw new PostNotFoundException($postId);
		}
		$rootId = $this->rootId($post);
		$this->advance($userId, $rootId, $post, $read);

		return $rootId;
	}

	/**
	 * Moves one watermark forward; it never moves backwards.
	 */
	private function advance(string $userId, string $rootId, Post $post, bool $read): void
	{
		$existing = $this->markers->find($userId, $rootId);
		$readAt = $existing?->readThroughAt;
		$readId = $existing?->readThroughPostId;
		$dismissedAt = $existing?->dismissedThroughAt;
		$dismissedId = $existing?->dismissedThroughPostId;
		if ($read) {
			if (!$this->isAtOrBefore($post, $readAt, $readId)) {
				$readAt = $post->publishedAt;
				$readId = $post->id;
			}
		} elseif (!$this->isAtOrBefore($post, $dismissedAt, $dismissedId)) {
			$dismissedAt = $post->publishedAt;
			$dismissedId = $post->id;
		}

		$this->markers->save(new ConversationMarker(
			id: ConversationMarker::idFor($userId, $rootId),
			userId: $userId,
			conversationId: $rootId,
			readThroughPostId: $readId,
			readThroughAt: $readAt,
			dismissedThroughPostId: $dismissedId,
			dismissedThroughAt: $dismissedAt,
		));
	}

	/**
	 * Scans the direct timeline newest-first and collects thread roots.
	 *
	 * The first post seen for a root is that thread's newest message inside
	 * the scanned window, so first-appearance order is newest-message order.
	 * With a limit, scanning stops at the first message of the next thread;
	 * `cursorPost` is the newest message of the last collected thread.
	 *
	 * @return array{roots: array<string, Post>, cursorPost: ?Post, hasMore: bool}
	 *
	 * @throws InvalidCursorException
	 */
	private function scanRoots(string $userId, ?int $limit, ?TimelineCursor $cursor, ?TimelineCursor $after = null): array
	{
		$roots = [];
		$cursorPost = null;
		$hasMore = false;
		$exhausted = false;
		$scanCursor = $cursor;
		$scanned = 0;

		while ($scanned < self::MAX_SCAN_POSTS) {
			$batch = $after !== null
				? $this->posts->directTimelineForUser($userId, self::SCAN_BATCH, null, $after)
				: $this->posts->directTimelineForUser($userId, self::SCAN_BATCH, $scanCursor);
			if ($batch === []) {
				$exhausted = true;
				break;
			}
			$scanned += count($batch);
			foreach ($batch as $post) {
				$rootId = $this->rootId($post);
				if (isset($roots[$rootId])) {
					continue;
				}
				if ($limit !== null && count($roots) >= $limit) {
					$hasMore = true;
					break 2;
				}
				$roots[$rootId] = $post;
				$cursorPost = $post;
			}
			$last = $batch[array_key_last($batch)];
			$scanCursor = new TimelineCursor($last->publishedAt, $last->id);
			if (count($batch) < self::SCAN_BATCH) {
				$exhausted = true;
				break;
			}
		}

		if (!$hasMore && !$exhausted) {
			// The scan cap was reached before the timeline was exhausted, so
			// more conversations may exist beyond it.
			$hasMore = true;
		}

		return ['roots' => $roots, 'cursorPost' => $cursorPost, 'hasMore' => $hasMore];
	}

	/**
	 * The account's view of one thread: participants, unread and mute state.
	 */
	private function summarize(string $userId, string $rootId): ?Conversation
	{
		$messages = $this->threadMessages($userId, $rootId);
		if ($messages === []) {
			return null;
		}

		$marker = $this->markers->find($userId, $rootId);
		$last = $messages[0];
		$newestOther = null;
		$participants = [];
		foreach ($messages as $message) {
			foreach ([$message->authorId, ...$message->recipientIds] as $actorId) {
				if ($actorId !== $userId) {
					$participants[$actorId] = true;
				}
			}
			if ($message->authorId !== $userId && $newestOther === null) {
				$newestOther = $message;
			}
		}

		$unread = $newestOther !== null && !$this->isAtOrBefore(
			$newestOther,
			$marker?->readThroughAt,
			$marker?->readThroughPostId,
		);
		$dismissed = $this->isAtOrBefore(
			$last,
			$marker?->dismissedThroughAt,
			$marker?->dismissedThroughPostId,
		);
		$participantIds = array_keys($participants);
		sort($participantIds, SORT_STRING);

		return new Conversation(
			id: $rootId,
			lastMessage: $last,
			unread: $unread,
			dismissed: $dismissed,
			muted: $this->conversationMutes?->find($userId, $rootId) !== null,
			participants: $participantIds,
		);
	}

	/**
	 * Every message of the thread the account may read, newest first.
	 *
	 * The walk follows `in_reply_to` downward from the root, so a deleted or
	 * never-received parent cannot orphan the replies below it. Messages are
	 * filtered by the same predicate as the direct timeline; traversal
	 * continues through hidden ones because a later reply can still be
	 * addressed to the account.
	 *
	 * @return list<Post>
	 */
	private function threadMessages(string $userId, string $rootId): array
	{
		$root = $this->posts->find($rootId);
		if ($root === null) {
			return [];
		}

		$messages = [];
		$queue = [$rootId];
		$seen = [$rootId => true];
		$visited = 0;
		while ($queue !== [] && $visited < self::MAX_THREAD_MESSAGES) {
			$id = array_shift($queue);
			$visited++;
			foreach ($this->posts->repliesTo($id, self::THREAD_PAGE) as $reply) {
				if (isset($seen[$reply->id])) {
					continue;
				}
				$seen[$reply->id] = true;
				$queue[] = $reply->id;
				if ($this->visibleTo($reply, $userId)) {
					$messages[$reply->id] = $reply;
				}
			}
		}
		if ($this->visibleTo($root, $userId)) {
			$messages[$rootId] = $root;
		}

		usort(
			$messages,
			static fn (Post $a, Post $b): int => $b->publishedAt <=> $a->publishedAt
				?: strcmp($b->id, $a->id),
		);

		return array_values($messages);
	}

	/**
	 * The direct-timeline visibility predicate: live, unarchived direct posts
	 * the account authored or was addressed to.
	 */
	private function visibleTo(Post $post, string $userId): bool
	{
		return $post->visibility === Visibility::Direct
			&& !$post->isDeleted()
			&& !$post->isArchived()
			&& ($post->authorId === $userId || in_array($userId, $post->recipientIds, true));
	}

	private function isBeforeCursor(Post $post, TimelineCursor $cursor): bool
	{
		if ($post->publishedAt < $cursor->publishedAt) {
			return true;
		}
		if ($post->publishedAt > $cursor->publishedAt) {
			return false;
		}

		return strcmp($post->id, $cursor->id) < 0;
	}

	/**
	 * @throws InvalidCursorException
	 */
	private function cursor(?string $before, ?string $beforeId = null): ?TimelineCursor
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
				return new TimelineCursor($timestamp, '');
			}

			return new TimelineCursor($timestamp, trim($beforeId));
		} catch (InvalidArgumentException) {
			throw new InvalidCursorException($before);
		}
	}

	private function rootId(Post $post): string
	{
		if (isset($this->rootCache[$post->id])) {
			return $this->rootCache[$post->id];
		}

		$root = $post;
		$seen = [$post->id => true];
		for ($depth = 0; $root->inReplyToId !== null && $depth < self::MAX_ROOT_DEPTH; $depth++) {
			$parentId = $root->inReplyToId;
			if (isset($seen[$parentId])) {
				break;
			}
			$parent = $this->posts->find($parentId);
			if ($parent === null || $parent->visibility !== Visibility::Direct) {
				break;
			}
			$seen[$parentId] = true;
			$root = $parent;
		}

		$this->rootCache[$post->id] = $root->id;
		return $root->id;
	}

	private function isAtOrBefore(Post $post, ?DateTimeImmutable $throughAt, ?string $throughId): bool
	{
		if ($throughAt === null || $throughId === null) {
			return false;
		}
		if ($post->publishedAt < $throughAt) {
			return true;
		}
		if ($post->publishedAt > $throughAt) {
			return false;
		}

		return strcmp($post->id, $throughId) <= 0;
	}
}
