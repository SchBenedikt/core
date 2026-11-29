<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;

use function array_fill_keys;
use function array_values;
use function count;
use function rawurldecode;
use function str_starts_with;
use function strcmp;
use function strlen;
use function substr;
use function usort;

/**
 * Familiar followers: the accounts the viewer follows that also follow a
 * given account — Mastodon's `familiar_followers` projection.
 *
 * The overlap is computed in PHP over the two permitted follow graphs
 * rather than one SQL self-join, so every privacy rule the projections
 * apply stays in one place: hidden collections answer empty, blocked or
 * inbound-blocked candidates and muted candidates are filtered out, and a
 * stale local actor URL never surfaces as a remote account. Each target
 * yields at most {@see self::MAX_ACCOUNTS_PER_TARGET} accounts in the
 * viewer's own follow order.
 */
final class FamiliarFollowersService
{
	public const MAX_ACCOUNTS_PER_TARGET = 10;

	public const MAX_TARGETS_PER_CALL = 20;

	/**
	 * Remote targets have no single follower query across local users, so
	 * the scan pages {@see FollowingRepository::followedActorsForActor()}
	 * up to this many accepted edges. Larger graphs under-report rather than
	 * scanning unboundedly.
	 */
	private const REMOTE_FOLLOWER_SCAN_LIMIT = 5000;

	private const REMOTE_FOLLOWER_PAGE = 500;

	public function __construct(
		private readonly FollowerRepository $followers,
		private readonly FollowingRepository $following,
		private readonly LocalActorDirectory $actors,
		private readonly ActivityFactory $activities,
		private readonly Clock $clock,
		private readonly ?BlockRepository $blocks = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
		private readonly ?MuteRepository $mutes = null,
		private readonly ?LocalActorProfileProvider $profiles = null,
	) {
	}

	/**
	 * The familiar followers of one target, as account ids (local user ids
	 * or remote actor URLs) in the viewer's follow order, newest first.
	 *
	 * @return list<string>
	 */
	public function familiarFor(string $viewerId, string $targetId): array
	{
		$viewerId = trim($viewerId);
		$targetId = trim($targetId);

		if ($viewerId === '' || $targetId === '' || $targetId === $viewerId
			|| !$this->actors->has($viewerId)
		) {
			return [];
		}

		$targetActorId = $this->actors->has($targetId)
			? $this->activities->actorId($targetId)
			: $targetId;

		if ($this->actors->has($targetId)
			&& $this->profiles?->profile($targetId)?->hideCollections === true
		) {
			return [];
		}

		if ($this->blocks?->findByActor($viewerId, $targetActorId) !== null
			|| $this->inboundBlocks?->isBlocked($viewerId, $targetActorId) === true
		) {
			return [];
		}

		$followerActorIds = $this->targetFollowerActorIds($targetId, $targetActorId);
		if ($followerActorIds === []) {
			return [];
		}

		$muted = array_fill_keys($this->mutes?->actorIds($viewerId, $this->clock->now()) ?? [], true);

		$accounts = [];
		foreach ($this->viewerFollowActorIds($viewerId) as $actorId) {
			if (!isset($followerActorIds[$actorId])) {
				continue;
			}

			$accountId = $this->accountIdForActor($actorId);
			if ($accountId === null || $accountId === $viewerId) {
				continue;
			}

			if ($this->blocks?->findByActor($viewerId, $actorId) !== null
				|| $this->inboundBlocks?->isBlocked($viewerId, $actorId) === true
				|| isset($muted[$actorId])
				|| isset($muted[$accountId])
			) {
				continue;
			}

			$accounts[$accountId] = $accountId;
			if (count($accounts) >= self::MAX_ACCOUNTS_PER_TARGET) {
				break;
			}
		}

		return array_values($accounts);
	}

	/**
	 * The actor ids following the target, as a set for membership checks.
	 *
	 * @return array<string, true>
	 */
	private function targetFollowerActorIds(string $targetId, string $targetActorId): array
	{
		$actorIds = [];

		if ($this->actors->has($targetId)) {
			foreach ($this->followers->actorIds($targetId) as $actorId) {
				$actorIds[$actorId] = true;
			}

			return $actorIds;
		}

		$scanned = 0;
		$offset = 0;
		while ($scanned < self::REMOTE_FOLLOWER_SCAN_LIMIT) {
			$page = $this->following->followedActorsForActor(
				$targetActorId,
				self::REMOTE_FOLLOWER_PAGE,
				$offset,
			);
			if ($page === []) {
				break;
			}

			foreach ($page as $edge) {
				$scanned++;
				if ($edge->state === FollowState::Accepted) {
					$actorIds[$this->activities->actorId($edge->localUserId)] = true;
				}
			}

			if (count($page) < self::REMOTE_FOLLOWER_PAGE) {
				break;
			}

			$offset += self::REMOTE_FOLLOWER_PAGE;
		}

		return $actorIds;
	}

	/**
	 * The actor ids the viewer follows, newest first, remote and local edges
	 * merged into one order.
	 *
	 * @return list<string>
	 */
	private function viewerFollowActorIds(string $viewerId): array
	{
		$viewerActor = $this->activities->actorId($viewerId);
		$edges = [];

		foreach ($this->following->followedActors($viewerId) as $followed) {
			$edges[] = [
				'actor' => $followed->actorId,
				'at' => $followed->followedAt,
				'key' => $followed->id,
			];
		}

		foreach ($this->followers->localFollowsByActor($viewerActor) as $follower) {
			$edges[] = [
				'actor' => $this->activities->actorId($follower->localUserId),
				'at' => $follower->followedAt,
				'key' => $follower->id,
			];
		}

		usort($edges, static function (array $a, array $b): int {
			$byTime = $b['at'] <=> $a['at'];

			return $byTime !== 0 ? $byTime : strcmp((string) $b['key'], (string) $a['key']);
		});

		$actorIds = [];
		foreach ($edges as $edge) {
			$actorIds[$edge['actor']] = $edge['actor'];
		}

		return array_values($actorIds);
	}

	/**
	 * Maps a local actor URL back to the local account id. A stale local URL
	 * — one whose account left the directory — answers null so it can never
	 * surface as a remote account; remote actor ids pass through untouched.
	 */
	private function accountIdForActor(string $actorId): ?string
	{
		$prefix = rtrim($this->activities->baseUrl(), '/') . '/@';
		if (str_starts_with($actorId, $prefix)) {
			$candidate = rawurldecode(substr($actorId, strlen($prefix)));

			return $candidate !== '' && $this->actors->has($candidate) ? $candidate : null;
		}

		return $actorId;
	}
}
