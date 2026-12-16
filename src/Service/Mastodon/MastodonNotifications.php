<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Timeline\FeedMarker;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

/**
 * Notification endpoints of the Mastodon compatibility API: single and
 * grouped notification lists, markers, per-notification reads, dismissals
 * and unread counts. Extracted verbatim from MastodonService; shared
 * plumbing (enablement, local-account guard, clock, remote status
 * presentation) resolves through MastodonSupport.
 */

final class MastodonNotifications
{
	/**
	 * Derived group keys are recomputed per row, so resolving one walks at
	 * most this many pages of unread notifications.
	 */
	private const GROUPED_KEY_SCAN_PAGES = 10;

	private const GROUPED_KEY_SCAN_PAGE = 200;

	private const MARKER_FEEDS = ['home', 'notifications', 'favourites'];

	public function __construct(
		private readonly MastodonSupport $support,
		private readonly ?NotificationService $notifications,
		private readonly ?MuteService $mutes,
		private readonly PostRepository $posts,
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?ReactionService $reactions,
		private readonly MastodonPresenter $presenter,
		private readonly ?FeedMarkerService $feedMarkers,
		private readonly ?Clock $clock,
	) {
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $excludeTypes
	 *
	 * @return list<array<string, mixed>>
	 */
	public function notifications(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		array $types = [],
		array $excludeTypes = [],
		?string $accountId = null,
	): array {
		$notifications = $this->fetchNotifications($userId, $limit, $maxId, $sinceId, $minId, $types, $excludeTypes, $accountId);
		// Local target posts load in one bounded read for the whole page
		// instead of one find per notification; remote targets keep their
		// per-item resolution (visibility + interactions are per-post).
		$postIds = [];
		foreach ($notifications as $notification) {
			if ($notification->postId !== null && $notification->postId !== '') {
				$postIds[$notification->postId] = true;
			}
		}
		$localById = $postIds === [] ? [] : $this->posts->findMany(array_keys($postIds));

		// Local targets present once for the whole page instead of through
		// the singular projection per notification. Deleted locals stay on
		// the Post path so the remote fallback below still runs for them.
		$presentable = [];
		foreach ($localById as $post) {
			if (!$post->isDeleted()) {
				$presentable[$post->id] = $post;
			}
		}
		$presentedById = [];
		if ($presentable !== []) {
			foreach ($this->presenter->statuses(array_values($presentable), $userId, filterAiHidden: false) as $presented) {
				$presentedById[(string) $presented['id']] = $presented;
			}
		}

		return array_map(
			fn (Notification $notification): array => $this->presentNotification(
				$notification,
				$userId,
				$presentedById[$notification->postId ?? ''] ?? ($localById[$notification->postId ?? ''] ?? null),
				true,
			),
			$notifications,
		);
	}

	/**
	 * Mastodon API v2 grouped notifications over a single page.
	 *
	 * Groups are derived from stored rows rather than a persisted group key:
	 * favourite/reblog notifications group by target post and twelve-hour
	 * bucket, follows group together per bucket, everything else stays
	 * ungrouped. Counts and sample accounts cover only the fetched page, so a
	 * group spanning a page boundary reports a lower bound.
	 *
	 * @return array{accounts: array<int, array<string, mixed>>, partial_accounts: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, notification_groups: array<int, array<string, mixed>>}
	 * @param list<string> $excludeTypes
	 * @param list<NotificationType|string> $groupedTypes
	 * @param list<string> $types
	 */
	public function groupedNotifications(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		array $types = [],
		array $excludeTypes = [],
		string $expandAccounts = 'all',
		array $groupedTypes = [],
		?string &$oldestNotificationId = null,
		?string $accountId = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		$notifications = $this->fetchNotifications(
			$userId,
			$limit,
			$maxId,
			$sinceId,
			$minId,
			$types,
			$excludeTypes,
			$accountId,
		);
		$oldestNotificationId = $notifications === [] ? null : $notifications[array_key_last($notifications)]->id;
		$groupableTypes = $this->notificationTypes($groupedTypes);

		$groups = [];
		foreach ($notifications as $notification) {
			$groups[$this->notificationGroupKey($notification, $groupableTypes)][] = $notification;
		}

		return $this->groupedEnvelope($groups, $userId, $expandAccounts);
	}

	/**
	 * One grouped-notifications envelope for an explicit set of groups.
	 *
	 * @param array<string, list<Notification>> $groups insertion-ordered,
	 *        each value newest first
	 *
	 * @return array{accounts: array<int, array<string, mixed>>, partial_accounts: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, notification_groups: array<int, array<string, mixed>>}
	 */
	private function groupedEnvelope(array $groups, string $userId, string $expandAccounts): array
	{
		$envelope = [
			'accounts' => [],
			'partial_accounts' => [],
			'statuses' => [],
			'notification_groups' => [],
		];
		if ($groups === []) {
			return $envelope;
		}

		$statusEntities = [];
		$sampleActorIds = [];

		// Group target statuses present once for the envelope instead of
		// through the singular projection per group; misses (remote or
		// deleted targets) keep the per-group resolution below.
		$targetPostIds = [];
		foreach ($groups as $members) {
			$newest = $members[0];
			if ($newest->postId !== null
				&& in_array($newest->type, [NotificationType::Favourite, NotificationType::Reblog, NotificationType::Mention], true)
			) {
				$targetPostIds[$newest->postId] = true;
			}
		}
		$presentedTargets = [];
		if ($targetPostIds !== []) {
			$presentable = [];
			foreach ($this->posts->findMany(array_keys($targetPostIds)) as $post) {
				if (!$post->isDeleted()) {
					$presentable[$post->id] = $post;
				}
			}
			if ($presentable !== []) {
				foreach ($this->presenter->statuses(array_values($presentable), $userId, filterAiHidden: false) as $presented) {
					$presentedTargets[(string) $presented['id']] = $presented;
				}
			}
		}

		foreach ($groups as $key => $members) {
			$newest = $members[0];
			$sampleIds = [];
			foreach ($members as $member) {
				if (in_array($member->actorId, $sampleIds, true)) {
					continue;
				}
				$sampleIds[] = $member->actorId;
				if (count($sampleIds) >= 8) {
					break;
				}
			}
			foreach ($sampleIds as $actorId) {
				$sampleActorIds[$actorId] = true;
			}

			$group = [
				'group_key' => $key,
				'notifications_count' => count($members),
				'type' => $newest->type->value,
				'most_recent_notification_id' => $newest->id,
				'page_min_id' => $members[count($members) - 1]->id,
				'page_max_id' => $newest->id,
				'latest_page_notification_at' => $newest->createdAt->format('Y-m-d\TH:i:s.000\Z'),
				'sample_account_ids' => $sampleIds,
			];
			if ($newest->postId !== null
				&& in_array($newest->type, [NotificationType::Favourite, NotificationType::Reblog, NotificationType::Mention], true)
			) {
				$group['status_id'] = $newest->postId;
				$status = $presentedTargets[$newest->postId] ?? $this->notificationStatusEntity($newest, $userId);
				if ($status !== null) {
					$statusEntities[$status['id'] ?? $newest->postId] = $status;
				}
			}
			$envelope['notification_groups'][] = $group;
		}

		$envelope['statuses'] = array_values($statusEntities);

		if ($expandAccounts === 'partial_avatars') {
			$primary = [];
			$secondary = [];
			foreach ($envelope['notification_groups'] as $group) {
				$first = $group['sample_account_ids'][0] ?? null;
				if ($first !== null) {
					$primary[$first] = true;
				}
				foreach (array_slice($group['sample_account_ids'], 1) as $actorId) {
					$secondary[$actorId] = true;
				}
			}
			$accounts = $this->presenter->actorAccountsFor([
				...array_keys($primary),
				...array_keys($secondary),
			]);
			foreach (array_keys($primary) as $actorId) {
				$envelope['accounts'][] = $this->partialAccount($accounts[$actorId] ?? $this->presenter->actorAccount($actorId));
			}
			foreach (array_keys($secondary) as $actorId) {
				if (!isset($primary[$actorId])) {
					$envelope['partial_accounts'][] = $this->partialAccount($accounts[$actorId] ?? $this->presenter->actorAccount($actorId));
				}
			}
		} else {
			$accounts = $this->presenter->actorAccountsFor(array_keys($sampleActorIds));
			foreach (array_keys($sampleActorIds) as $actorId) {
				$envelope['accounts'][] = $accounts[$actorId] ?? $this->presenter->actorAccount($actorId);
			}
		}

		return $envelope;
	}

	/**
	 * @return array<int, Notification>
	 * @param list<string> $excludeTypes
	 * @param list<string> $types
	 */
	private function fetchNotifications(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		array $types,
		array $excludeTypes,
		?string $accountId = null,
	): array {
		$service = $this->requireNotifications();
		try {
			[$before, $beforeId, $after, $afterId] = $this->notificationCursor(
				$service,
				$userId,
				$maxId,
				$sinceId ?? $minId,
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		$include = $this->notificationTypes($types);
		if ($types !== [] && $include === []) {
			return [];
		}

		try {
			return $service->listFor(
				$userId,
				$this->support->clamp($limit),
				$before,
				$beforeId,
				$after,
				$afterId,
				$include,
				$this->notificationTypes($excludeTypes),
				$this->mutes?->notificationActorIds($userId) ?? [],
				$accountId === '' ? null : $accountId,
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * @param list<NotificationType|string> $groupableTypes
	 */
	private function notificationGroupKey(Notification $notification, array $groupableTypes = []): string
	{
		$type = $notification->type;
		$bucket = intdiv($notification->createdAt->getTimestamp(), 12 * 3600);
		$groupable = $groupableTypes === []
			? [NotificationType::Favourite, NotificationType::Reblog, NotificationType::Follow]
			: $groupableTypes;
		if (($type === NotificationType::Favourite || $type === NotificationType::Reblog)
			&& $notification->postId !== null
			&& in_array($type, $groupable, true)
		) {
			return $type->value . '-' . $notification->postId . '-' . $bucket;
		}
		if ($type === NotificationType::Follow && in_array($type, $groupable, true)) {
			return 'follow-' . $bucket;
		}

		return 'ungrouped-' . $notification->id;
	}

	/**
	 * @param array<string, mixed> $account
	 * @return array<string, mixed>
	 */
	private function partialAccount(array $account): array
	{
		return [
			'id' => $account['id'] ?? '',
			'acct' => $account['acct'] ?? '',
			'locked' => $account['locked'] ?? false,
			'bot' => $account['bot'] ?? false,
			'url' => $account['url'] ?? '',
			'avatar' => $account['avatar'] ?? '',
			'avatar_static' => $account['avatar_static'] ?? ($account['avatar'] ?? ''),
			'avatar_description' => $account['avatar_description'] ?? null,
		];
	}

	/**
	 * The Mastodon marker feeds this instance understands. The names double
	 * as the native feed-marker names: `home` anchors on the last seen
	 * status, `notifications` on the last read notification id, and
	 * `favourites` is accepted for client compatibility even though no
	 * favourites timeline exists here.
	 */

	/**
	 * `GET /markers`: every supported feed's read anchor. Unset feeds
	 * report a null `last_read_id`, matching the reference shape.
	 *
	 * @return array<string, array{last_read_id: ?string}>
	 */
	public function markers(string $userId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireFeedMarkers();

		$result = [];
		foreach (self::MARKER_FEEDS as $feed) {
			$marker = $service->marker($userId, $feed);
			$result[$feed] = ['last_read_id' => $marker?->anchorPostId];
		}

		return $result;
	}

	/**
	 * `PUT /markers`: advance or clear the read anchors named in the body.
	 *
	 * The body is the Mastodon shape — a map of feed name to
	 * `{last_read_id}`. A null id clears the marker; unknown feed keys are
	 * ignored so newer clients stay compatible. Anchors only move forward,
	 * so a client rewinding a feed sees the stored position, not its own.
	 *
	 * @param array<string, mixed> $body
	 *
	 * @return array<string, array{last_read_id: ?string}>
	 */
	public function updateMarkers(string $userId, array $body): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireFeedMarkers();
		$now = Time::toSecondPrecision(($this->clock ?? new SystemClock())->now());

		foreach (self::MARKER_FEEDS as $feed) {
			if (!array_key_exists($feed, $body)) {
				continue;
			}

			$value = $body[$feed];
			if (!is_array($value)) {
				throw new MastodonRequestException(422, 'validation_failed', 'Each marker feed needs an object with last_read_id.');
			}

			$lastReadId = $value['last_read_id'] ?? null;
			if ($lastReadId === null) {
				$service->reset($userId, $feed);
				continue;
			}

			if (!is_string($lastReadId) || $lastReadId === ''
				|| strlen($lastReadId) > FeedMarker::MAX_POST_ID_LENGTH
			) {
				throw new MastodonRequestException(422, 'validation_failed', 'last_read_id must be a non-empty string.');
			}

			$service->advance($userId, $feed, $lastReadId, $now);
		}

		return $this->markers($userId);
	}

	/**
	 * Projects one recipient-owned notification without paging through the
	 * newest notification list. Streaming hosts use this for durable event
	 * replay, where the notification may be older than a normal page.
	 *
	 * @return array<string, mixed>|null
	 */
	public function notificationById(string $userId, string $id): ?array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		try {
			$notification = $service->find($id);
			$mutedActors = $this->mutes?->notificationActorIds($userId) ?? [];
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		if ($notification === null
			|| $notification->recipientId !== $userId
			|| !$notification->isVisible()
			|| $notification->isRead()
			|| in_array($notification->actorId, $mutedActors, true)
		) {
			return null;
		}

		return $this->presentNotification($notification, $userId);
	}

	/**
	 * @param Post|array<string, mixed>|null $localStatus local post or its precomputed presenter projection
	 * @return array<string, mixed>
	 */
	private function presentNotification(Notification $notification, string $userId, Post|array|null $localStatus = null, bool $localResolved = false): array
	{
		return $this->presenter->notification(
			$notification,
			$this->notificationStatus($notification, $userId, $localStatus, $localResolved),
		);
	}

	/**
	 * The status projection attached to a notification, or null when the
	 * target is gone or not visible to the recipient.
	 *
	 * @param Post|array<string, mixed>|null $localStatus local post or its precomputed presenter projection
	 * @return Post|array<string, mixed>|null
	 */
	private function notificationStatus(Notification $notification, string $userId, Post|array|null $localStatus = null, bool $localResolved = false): Post|array|null
	{
		if (is_array($localStatus)) {
			return $localStatus;
		}
		$status = $localResolved
			? $localStatus
			: ($notification->postId === null ? null : $this->posts->find($notification->postId));
		if ($status?->isDeleted() === true) {
			$status = null;
		}
		if ($status === null && $notification->postId !== null && $this->remotePosts !== null) {
			$remote = $this->remotePosts->findPostByObjectId($notification->postId);
			if ($remote !== null && $remote->deletedAt === null) {
				try {
					$remote = $this->support->remotePost($userId, $remote->objectId);
					$interactions = $this->reactions?->remoteInteractionsFor($userId, $remote);
					$status = $this->support->remoteStatus(
						$remote,
						($interactions['viewer']['favourited'] ?? false) === true,
						($interactions['viewer']['reblogged'] ?? false) === true,
						$userId,
					);
				} catch (MastodonRequestException) {
					// A notification never grants access to a private or unfollowed
					// remote status; keep the event but omit its status projection.
				}
			}
		}

		return $status;
	}

	/**
	 * The presented status entity for the grouped-notifications envelope.
	 *
	 * @return array<string, mixed>|null
	 */
	private function notificationStatusEntity(Notification $notification, string $userId): ?array
	{
		$status = $this->notificationStatus($notification, $userId);
		if (is_array($status)) {
			return $status;
		}
		if ($status === null) {
			return null;
		}

		return $this->presenter->status($status, $userId);
	}

	/**
	 * Dismisses one notification by setting its durable read marker.
	 *
	 * The id is scoped to the caller. A missing or foreign id is a 404; a
	 * repeat dismiss of the caller's already-read row is a successful no-op.
	 */
	public function dismissNotification(string $userId, string $id): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		try {
			if (!$service->markRead($userId, $id, $this->support->now())) {
				throw new MastodonRequestException(404, 'not_found', 'Notification not found.');
			}
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * Marks every unread notification of the caller as read.
	 *
	 * Repeating clear is a successful no-op. New notifications recorded after
	 * the clear are unread again because they are new rows.
	 */
	public function clearNotifications(string $userId): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		try {
			$service->markAllRead($userId, $this->support->now());
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * Returns the capped unread count with the same local filters as the list.
	 *
	 * @param list<string> $types
	 * @param list<string> $excludeTypes
	 */
	public function notificationUnreadCount(
		string $userId,
		int $limit,
		array $types = [],
		array $excludeTypes = [],
		?string $accountId = null,
	): int {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$include = $this->notificationTypes($types);
		if ($types !== [] && $include === []) {
			return 0;
		}

		try {
			$count = $service->unreadCount(
				$userId,
				$accountId === '' ? null : $accountId,
				$include,
				$this->notificationTypes($excludeTypes),
				$this->mutes?->notificationActorIds($userId) ?? [],
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		return min(max(1, $limit), $count);
	}

	/**
	 * Mastodon API v2 grouped unread count.
	 *
	 * Counts distinct derived group keys over the newest unread notifications,
	 * bounded by `limit` like the reference API (default 100, max 1000). The
	 * count is a lower bound when more unread notifications exist than the
	 * bound, matching how the reference paginates groups by id range.
	 *
	 * @param list<string> $groupedTypes
	 * @param list<string> $types
	 * @param list<string> $excludeTypes
	 */
	public function groupedNotificationUnreadCount(
		string $userId,
		int $limit,
		array $groupedTypes = [],
		array $types = [],
		array $excludeTypes = [],
		?string $accountId = null,
	): int {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$include = $this->notificationTypes($types);
		if ($types !== [] && $include === []) {
			return 0;
		}

		try {
			$notifications = $service->listFor(
				$userId,
				max(1, min(1000, $limit)),
				null,
				null,
				null,
				null,
				$include,
				$this->notificationTypes($excludeTypes),
				$this->mutes?->notificationActorIds($userId) ?? [],
				$accountId === '' ? null : $accountId,
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		$groupableTypes = $this->notificationTypes($groupedTypes);
		$keys = [];
		foreach ($notifications as $notification) {
			$keys[$this->notificationGroupKey($notification, $groupableTypes)] = true;
		}

		return count($keys);
	}

	/**
	 * One group of the Mastodon v2 notifications API by its derived key.
	 *
	 * Group keys are not persisted, so resolving one walks the newest unread
	 * pages (bounded by GROUPED_KEY_SCAN_PAGES) and recomputes the derived
	 * key for every row. Aggregates cover the scanned rows only.
	 *
	 * @return array{accounts: array<int, array<string, mixed>>, partial_accounts: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, notification_groups: array<int, array<string, mixed>>}|null
	 */
	public function groupedNotification(
		string $userId,
		string $groupKey,
		string $expandAccounts = 'all',
	): ?array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$members = $this->groupedKeyMembers($userId, $groupKey, $service);
		if ($members === null) {
			return null;
		}

		$envelope = $this->groupedEnvelope([$groupKey => $members], $userId, $expandAccounts);

		return $envelope['notification_groups'] === [] ? null : $envelope;
	}

	/**
	 * Dismisses every unread notification belonging to one derived group key.
	 *
	 * Like the reference `destroy_all`, an unknown or empty group is a
	 * successful no-op rather than a 404.
	 */
	public function dismissGroupedNotification(string $userId, string $groupKey): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$members = $this->groupedKeyMembers($userId, $groupKey, $service);
		if ($members === null) {
			return;
		}

		try {
			foreach ($members as $member) {
				$service->markRead($userId, $member->id, $this->support->now());
			}
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * @return list<Notification>|null null when the key resolves to no
	 *         notification of this recipient
	 */
	private function groupedKeyMembers(
		string $userId,
		string $groupKey,
		NotificationService $service,
	): ?array {
		$muted = $this->mutes?->notificationActorIds($userId) ?? [];

		if (str_starts_with($groupKey, 'ungrouped-')) {
			$notification = $service->find(substr($groupKey, strlen('ungrouped-')));
			if ($notification === null
				|| $notification->recipientId !== $userId
				|| $notification->isRead()
				|| !$notification->isVisible()
				|| in_array($notification->actorId, $muted, true)
			) {
				return null;
			}

			return [$notification];
		}

		$members = [];
		$before = null;
		$beforeId = null;
		for ($page = 0; $page < self::GROUPED_KEY_SCAN_PAGES; $page++) {
			try {
				$rows = $service->listFor(
					$userId,
					self::GROUPED_KEY_SCAN_PAGE,
					$before,
					$beforeId,
					null,
					null,
					[],
					[],
					$muted,
				);
			} catch (DatabaseException) {
				throw new MastodonRequestException(
					503,
					'notifications_unavailable',
					'Notification storage is not available.',
				);
			}
			if ($rows === []) {
				break;
			}
			foreach ($rows as $notification) {
				if ($this->notificationGroupKey($notification) === $groupKey) {
					$members[] = $notification;
				}
			}
			if (count($rows) < self::GROUPED_KEY_SCAN_PAGE) {
				break;
			}
			$last = $rows[array_key_last($rows)];
			$before = $last->createdAt;
			$beforeId = $last->id;
		}

		return $members === [] ? null : $members;
	}

	/**
	 * @param list<string> $values
	 *
	 * @return list<NotificationType>
	 */
	private function notificationTypes(array $values): array
	{
		$types = [];
		foreach ($values as $value) {
			$type = NotificationType::tryFrom(trim($value));
			if ($type !== null) {
				$types[$type->value] = $type;
			}
		}

		return array_values($types);
	}

	/**
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function notificationCursor(
		NotificationService $service,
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
		$beforeId = null;
		if ($maxId !== null && $maxId !== '') {
			$notification = $this->notificationCursorNotification($service, $userId, $maxId);
			$before = $notification->createdAt;
			$beforeId = $notification->id;
		}

		$after = null;
		$afterId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$notification = $this->notificationCursorNotification($service, $userId, $sinceId);
			$after = $notification->createdAt;
			$afterId = $notification->id;
		}

		return [$before, $beforeId, $after, $afterId];
	}

	private function notificationCursorNotification(
		NotificationService $service,
		string $userId,
		string $id,
	): Notification {
		$notification = $service->find($id);
		if ($notification === null || $notification->recipientId !== $userId) {
			throw new MastodonRequestException(404, 'not_found', 'Notification cursor not found.');
		}

		return $notification;
	}

	private function requireNotifications(): NotificationService
	{
		if ($this->notifications === null) {
			throw new MastodonRequestException(
				503,
				'notifications_not_configured',
				'Notification storage is not configured.',
			);
		}

		return $this->notifications;
	}

	private function requireFeedMarkers(): FeedMarkerService
	{
		if ($this->feedMarkers === null) {
			throw new MastodonRequestException(503, 'markers_not_configured', 'Feed markers are not configured.');
		}

		return $this->feedMarkers;
	}

}
