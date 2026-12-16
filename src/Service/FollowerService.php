<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\BatchFollowerCounts;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The follow graph as a use case.
 *
 * A Follow is idempotent by (local user, actor): repeating it refreshes the
 * inbox and keeps the id, so a peer that retries its Follow request cannot
 * produce duplicate deliveries.
 */
final class FollowerService
{
	/** Matches the indexed column in {@see \AlohaSocial\Core\Domain\Federation\FollowerSchema}. */
	public const MAX_ACTOR_LENGTH = 255;

	public const MAX_INBOX_LENGTH = 512;

	public const DEFAULT_LIMIT = 20;

	public const MAX_LIMIT = 100;

	public function __construct(
		private readonly FollowerRepository $followers,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
	) {
	}

	/**
	 * @param bool                 $local            true for a local-to-local edge, which has no remote delivery
	 * @param bool                 $requiresApproval store a locked account's Follow as pending
	 * @param array<string, mixed> $followActivity   the original Follow, for a later Accept/Reject
	 */
	public function follow(
		FollowActor $command,
		bool $local = false,
		bool $requiresApproval = false,
		array $followActivity = [],
	): FollowResult {
		$localUserId = trim($command->localUserId);
		$actorId = trim($command->actorId);
		$inboxUrl = trim($command->inboxUrl);
		$sharedInboxUrl = $command->sharedInboxUrl === null ? null : trim($command->sharedInboxUrl);
		if ($sharedInboxUrl === '') {
			$sharedInboxUrl = null;
		}

		$errors = [];

		if ($localUserId === '') {
			$errors['user'] = 'A follower needs a local user.';
		}

		if (!$this->isAbsoluteHttpUrl($actorId)) {
			$errors['actor'] = 'actor must be an absolute http(s) URL.';
		} elseif (mb_strlen($actorId) > self::MAX_ACTOR_LENGTH) {
			$errors['actor'] = 'actor may be at most ' . self::MAX_ACTOR_LENGTH . ' characters long.';
		}

		if (!$this->isAbsoluteHttpUrl($inboxUrl)) {
			$errors['inbox'] = 'inbox must be an absolute http(s) URL.';
		} elseif (mb_strlen($inboxUrl) > self::MAX_INBOX_LENGTH) {
			$errors['inbox'] = 'inbox may be at most ' . self::MAX_INBOX_LENGTH . ' characters long.';
		}

		if ($sharedInboxUrl !== null) {
			if (!$this->isAbsoluteHttpUrl($sharedInboxUrl)) {
				$errors['shared_inbox'] = 'shared_inbox must be an absolute http(s) URL.';
			} elseif (mb_strlen($sharedInboxUrl) > self::MAX_INBOX_LENGTH) {
				$errors['shared_inbox'] = 'shared_inbox may be at most '
					. self::MAX_INBOX_LENGTH . ' characters long.';
			}
		}

		if ($errors !== []) {
			throw new ValidationException($errors);
		}

		$existing = $this->followers->findByActor($localUserId, $actorId);
		if ($existing !== null) {
			// An account that was locked when the request arrived may have
			// been unlocked since. A new Follow is then an acceptance.
			if ($existing->state === FollowState::Pending && !$requiresApproval) {
				$this->followers->updateState($existing->id, $localUserId, FollowState::Pending, FollowState::Accepted);
				$existing = $existing->withState(FollowState::Accepted);
			}

			if ($existing->inboxUrl === $inboxUrl
				&& ($sharedInboxUrl === null || $existing->sharedInboxUrl === $sharedInboxUrl)
				&& ($followActivity === [] || $existing->followActivity === $followActivity)
			) {
				return new FollowResult($existing, false);
			}

			$updated = $existing->withInbox($inboxUrl, $sharedInboxUrl, $followActivity);
			$this->followers->updateInbox($updated);

			return new FollowResult($updated, false);
		}

		$follower = new Follower(
			id: $this->ids->generate(),
			localUserId: $localUserId,
			actorId: $actorId,
			inboxUrl: $inboxUrl,
			followedAt: Time::toSecondPrecision($this->clock->now()),
			sharedInboxUrl: $sharedInboxUrl,
			local: $local,
			state: $requiresApproval ? FollowState::Pending : FollowState::Accepted,
			followActivity: $followActivity,
		);

		$this->followers->insert($follower);

		return new FollowResult($follower, true);
	}

	/**
	 * @return bool whether the follower existed and belonged to the caller
	 */
	public function unfollow(string $localUserId, string $followerId): bool
	{
		return $this->followers->remove($followerId, $localUserId);
	}

	/**
	 * Removes a local-to-local edge. A missing or remote edge is ignored.
	 *
	 * @return bool whether a local edge was removed
	 */
	public function unfollowLocalByActor(string $localUserId, string $actorId): bool
	{
		$existing = $this->followers->findByActor(trim($localUserId), trim($actorId));
		if ($existing === null || !$existing->local) {
			return false;
		}

		return $this->followers->removeByActor($existing->localUserId, $existing->actorId);
	}

	/**
	 * Removes the edge for an actor, for an inbound Undo(Follow).
	 *
	 * @return bool whether the actor was a follower
	 */
	public function unfollowByActor(string $localUserId, string $actorId): bool
	{
		return $this->followers->removeByActor($localUserId, $actorId);
	}

	/**
	 * The stored edge of one actor on one local account, or null.
	 */
	public function edge(string $localUserId, string $actorId): ?Follower
	{
		return $this->followers->findByActor($localUserId, $actorId);
	}

	/**
	 * The edge created by one Follow activity id, across every local
	 * account the actor follows.
	 *
	 * The Follow id lives inside the stored activity, so the lookup pages
	 * the actor's edges; the bound keeps an unknown id from scanning
	 * forever. An actor follows a handful of accounts in practice, so the
	 * common case is one page.
	 */
	public function edgeByFollowActivityId(string $actorId, string $activityId): ?Follower
	{
		$activityId = trim($activityId);
		if ($activityId === '') {
			return null;
		}

		$offset = 0;
		do {
			$page = $this->followers->followersForActor($actorId, 100, $offset);
			foreach ($page as $follower) {
				$id = $follower->followActivity['id'] ?? null;
				if (is_string($id) && $id === $activityId) {
					return $follower;
				}
			}

			$offset += count($page);
		} while (count($page) === 100 && $offset < 1000);

		return null;
	}

	/**
	 * @return list<Follower>
	 *
	 * @throws InvalidCursorException
	 */
	public function followers(string $localUserId, int $limit = self::DEFAULT_LIMIT, ?string $before = null): array
	{
		$clamped = max(1, min(self::MAX_LIMIT, $limit));

		return $this->followers->followers($localUserId, $clamped, $this->cursor($before));
	}

	public function count(string $localUserId): int
	{
		return $this->followers->count($localUserId);
	}

	/**
	 * @param list<string> $userIds
	 * @return array<string, int> accepted-follower counts keyed by user id
	 */
	public function countsForUsers(array $userIds): array
	{
		if ($this->followers instanceof BatchFollowerCounts) {
			return $this->followers->acceptedFollowersCountsForLocalUsers($userIds);
		}

		$counts = [];
		foreach ($userIds as $userId) {
			$counts[$userId] = $this->followers->count($userId);
		}

		return $counts;
	}

	/**
	 * @param list<string> $actorIds
	 * @return array<string, int> local accepted-follower counts keyed by actor id
	 */
	public function localFollowingCountsForActors(array $actorIds): array
	{
		if ($this->followers instanceof BatchFollowerCounts) {
			return $this->followers->localFollowingCountsForActors($actorIds);
		}

		$counts = [];
		foreach ($actorIds as $actorId) {
			$counts[$actorId] = $this->followers->localFollowingCount($actorId);
		}

		return $counts;
	}

	/**
	 * Pending requests for one local account, newest first.
	 *
	 * @return list<Follower>
	 *
	 * @throws InvalidCursorException
	 */
	public function pending(
		string $localUserId,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
	): array
	{
		return $this->followers->pending(
			$localUserId,
			max(1, min(self::MAX_LIMIT, $limit)),
			$this->cursor($before),
		);
	}

	public function find(string $followerId): ?Follower
	{
		return $this->followers->find($followerId);
	}

	/**
	 * Whether the actor holds an accepted follow edge on the local account.
	 * Pending requests must not grant followers-only access.
	 */
	public function isAcceptedFollower(string $localUserId, string $actorId): bool
	{
		$follower = $this->followers->findByActor($localUserId, $actorId);

		return $follower !== null && !$follower->isPending();
	}

	/**
	 * One page of the public followers collection, newest first.
	 *
	 * @return list<string>
	 */
	public function actorIdsPage(string $localUserId, int $limit, int $offset): array
	{
		return $this->followers->actorIdsPage($localUserId, $limit, $offset);
	}

	/**
	 * Every follower actor id, newest first, for the public collection.
	 *
	 * @return list<string>
	 */
	public function actorIds(string $localUserId): array
	{
		return $this->followers->actorIds($localUserId);
	}

	/**
	 * @throws InvalidCursorException
	 */
	private function cursor(?string $before): ?DateTimeImmutable
	{
		if ($before === null || trim($before) === '') {
			return null;
		}

		try {
			return Time::parse(trim($before));
		} catch (InvalidArgumentException) {
			throw new InvalidCursorException($before);
		}
	}

	/**
	 * Only absolute http(s) URLs are accepted: a follower without a reachable
	 * inbox would sit in the graph and silently never receive anything.
	 */
	private function isAbsoluteHttpUrl(string $value): bool
	{
		if ($value === '' || trim($value) !== $value) {
			return false;
		}

		if (filter_var($value, FILTER_VALIDATE_URL) === false) {
			return false;
		}

		$scheme = parse_url($value, PHP_URL_SCHEME);
		$host = parse_url($value, PHP_URL_HOST);

		return is_string($scheme)
			&& in_array(strtolower($scheme), ['http', 'https'], true)
			&& is_string($host)
			&& $host !== '';
	}
}
