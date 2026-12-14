<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterMatch;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\LocalAccountService;

use function array_keys;
use function array_slice;
use function count;
use function is_array;
use function is_string;
use function max;
use function min;

/**
 * Applies the reader's keyword rules to the local notification projection.
 *
 * Shared by the list handler and the unread-count handler so both agree:
 * previously the list subtracted only the hidden unread on its own page and
 * the count endpoint returned the raw total, so the badge and the page
 * disagreed and a page full of hidden rows still ended pagination.
 *
 * The unread adjustment walks the owner's unread rows in id-cursor pages
 * and counts hidden unread rows globally, not only on the returned page.
 * The list fill scans raw pages past hidden rows within a bounded budget
 * and reports `has_more` from the scan, cursoring from the last kept row
 * when visible surplus was scanned (so surplus is not skipped) and from
 * the last scanned row otherwise.
 */
final class NotificationFilter
{
	/** Scan budget for one list request, in raw rows. */
	public const SCAN_LIMIT = 200;

	public function __construct(
		private readonly LocalAccountService $accounts,
		private readonly ?FilterService $filters = null,
		private readonly ?PostRepository $posts = null,
	) {
	}

	public function applies(): bool
	{
		return $this->filters !== null && $this->posts !== null;
	}

	/**
	 * @param list<array<string, mixed>> $notifications
	 *
	 * @return array{notifications: list<array<string, mixed>>, hidden_unread: int}
	 */
	public function filterPage(string $userId, array $notifications): array
	{
		if (!$this->applies()) {
			return ['notifications' => $notifications, 'hidden_unread' => 0];
		}

		$kept = [];
		$hiddenUnread = 0;
		$postsById = $this->loadPosts($notifications);
		foreach ($notifications as $notification) {
			$match = $this->matchFor($userId, $notification, $postsById);
			if ($match?->action === FilterAction::Hide) {
				if (($notification['read'] ?? false) !== true) {
					$hiddenUnread++;
				}

				continue;
			}

			if ($match !== null) {
				$notification['filtered'] = [$this->filters->filterBlock($match)];
			}

			$kept[] = $notification;
		}

		return ['notifications' => $kept, 'hidden_unread' => $hiddenUnread];
	}

	/**
	 * The globally filtered unread count: the raw total minus every hidden
	 * unread row, walked with the id cursor so rows beyond the first page
	 * are counted too.
	 */
	public function unreadCount(string $userId): int
	{
		$raw = $this->accounts->unreadCount($userId);
		if (!$this->applies() || $raw === 0) {
			return $raw;
		}

		$hiddenUnread = 0;
		$before = null;
		do {
			$page = $this->accounts->notifications(
				$userId,
				LocalAccountService::MAX_NOTIFICATION_LIMIT,
				$before,
			);
			$rows = is_array($page['notifications'] ?? null) ? $page['notifications'] : [];
			if ($rows === []) {
				break;
			}

			$hiddenUnread += $this->filterPage($userId, $rows)['hidden_unread'];
			$next = is_string($page['next_before'] ?? null) ? $page['next_before'] : null;
			if ($next === null || $next === $before) {
				break;
			}

			$before = $next;
		} while (true);

		return max(0, $raw - $hiddenUnread);
	}

	/**
	 * Fills one visible page past hidden rows.
	 *
	 * Scans raw pages from `$before` until `$limit` visible rows are kept,
	 * the raw list ends, or the scan budget is spent. `has_more` is true
	 * when rows remain beyond the cursor: visible surplus in the scanned
	 * batch, more raw rows, or a budget cut short. The next cursor is the
	 * last kept row when surplus exists (the next page resumes there) and
	 * the last scanned row otherwise.
	 *
	 * @return array{notifications: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string, scanned: int}
	 */
	public function page(string $userId, int $limit, ?string $before): array
	{
		if (!$this->applies()) {
			$page = $this->accounts->notifications($userId, $limit, $before);

			return [
				'notifications' => $page['notifications'],
				'has_more' => (bool) ($page['has_more'] ?? false),
				'next_before' => $page['next_before'] ?? null,
				'next_before_id' => $page['next_before_id'] ?? null,
				'scanned' => (int) ($page['scanned'] ?? count($page['notifications'])),
			];
		}

		$kept = [];
		$cursor = $before;
		$scanned = 0;
		$hasMore = false;
		$nextBefore = null;

		while (count($kept) < $limit && $scanned < self::SCAN_LIMIT) {
			$requested = min(LocalAccountService::MAX_NOTIFICATION_LIMIT, self::SCAN_LIMIT - $scanned);
			$raw = $this->accounts->notifications($userId, $requested, $cursor);
			$rows = is_array($raw['notifications'] ?? null) ? $raw['notifications'] : [];
			if ($rows === []) {
				$hasMore = false;
				$nextBefore = null;
				break;
			}

			$scanned += count($rows);
			$visible = $this->filterPage($userId, $rows)['notifications'];
			$surplus = false;
			foreach ($visible as $row) {
				if (count($kept) < $limit) {
					$kept[] = $row;
				} else {
					$surplus = true;
				}
			}

			$lastScannedId = self::rowId($rows[count($rows) - 1]);
			$rawHasMore = (bool) ($raw['has_more'] ?? false);

			if (count($kept) >= $limit) {
				$hasMore = $surplus || $rawHasMore;
				$nextBefore = $hasMore
					? ($surplus ? self::rowId($kept[count($kept) - 1]) : $lastScannedId)
					: null;
				break;
			}

			if (!$rawHasMore) {
				$hasMore = false;
				$nextBefore = null;
				break;
			}

			$cursor = is_string($raw['next_before'] ?? null) ? $raw['next_before'] : $lastScannedId;
			$hasMore = true;
			$nextBefore = $cursor;
		}

		// The budget cut the scan short (for example a fully hidden page):
		// there may be more, and the client resumes from the last scanned id.
		if ($scanned >= self::SCAN_LIMIT && count($kept) < $limit && $nextBefore === null) {
			$hasMore = true;
			$nextBefore = $cursor;
		}

		return [
			'notifications' => array_slice($kept, 0, $limit),
			'has_more' => $hasMore,
			'next_before' => $hasMore ? $nextBefore : null,
			'next_before_id' => $hasMore ? $nextBefore : null,
			'scanned' => $scanned,
		];
	}

	/**
	 * Loads every post a page of notifications names in one bounded read.
	 *
	 * The unread walk visits each raw page once, so per-row `find()` calls
	 * made this O(unread) queries on every badge poll and list request.
	 *
	 * @param list<array<string, mixed>> $notifications
	 *
	 * @return array<string, Post>
	 */
	private function loadPosts(array $notifications): array
	{
		if ($this->posts === null) {
			return [];
		}

		$ids = [];
		foreach ($notifications as $notification) {
			$postId = $notification['post_id'] ?? null;
			if (is_string($postId) && $postId !== '') {
				$ids[$postId] = true;
			}
		}

		return $ids === [] ? [] : $this->posts->findMany(array_keys($ids));
	}

	/**
	 * @param array<string, mixed> $notification
	 * @param array<string, Post>  $postsById
	 */
	private function matchFor(string $userId, array $notification, array $postsById): ?FilterMatch
	{
		$postId = $notification['post_id'] ?? null;
		if (!is_string($postId) || $this->filters === null) {
			return null;
		}

		$post = $postsById[$postId] ?? null;
		if ($post === null || $post->isDeleted()) {
			return null;
		}

		return $this->filters->matchPost($userId, FilterContext::Notifications, $post);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function rowId(array $row): ?string
	{
		$id = $row['id'] ?? null;

		return is_string($id) ? $id : null;
	}
}
