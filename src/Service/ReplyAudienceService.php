<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;

use function array_filter;
use function array_values;

/**
 * The `followed` reply mode's audience check.
 *
 * A reader who picks `followed` still sees every non-reply row; a reply only
 * survives when its author is an account the reader follows on any of the
 * three graphs the instance knows: a local account, an ActivityPub actor or
 * an AT Protocol subject. The check is a display filter applied after the
 * timeline's own visibility, block and warning rules — it never widens what
 * a reader may see and it is not an authorization decision.
 *
 * The followed set is built once per page request by {@see followedSet()};
 * callers then test each candidate row with {@see isHiddenReply()}.
 */
final class ReplyAudienceService
{
	public function __construct(
		private readonly ?FollowingRepository $following = null,
		private readonly ?AtprotoFollowRepository $atprotoFollows = null,
		private readonly ?LocalRelationshipService $relationships = null,
	) {
	}

	/**
	 * Every account id the viewer follows, keyed for O(1) lookup.
	 *
	 * The set mixes the three id spaces a timeline row can carry: local
	 * user ids (local posts), ActivityPub actor ids (remote posts) and AT
	 * Protocol subject DIDs (remote posts authored through AT Protocol).
	 *
	 * @return array<string, true>
	 */
	public function followedSet(string $viewerId): array
	{
		$set = [];

		foreach ($this->relationships?->localFollowingUserIds($viewerId) ?? [] as $authorId) {
			$set[$authorId] = true;
		}

		foreach ($this->following?->followedActors($viewerId) ?? [] as $followed) {
			if ($followed->state === FollowState::Accepted) {
				$set[$followed->actorId] = true;
			}
		}

		foreach ($this->atprotoFollows?->forUser($viewerId) ?? [] as $follow) {
			if ($follow->state === AtprotoFollow::ACTIVE) {
				$set[$follow->subjectDid] = true;
			}
		}

		return $set;
	}

	/**
	 * The posts of one fetched batch that survive the `followed` reply mode.
	 * A null set means the mode does not apply and rows pass through.
	 *
	 * @param list<Post|RemotePost>      $posts
	 * @param array<string, true>|null   $followed ids from {@see followedSet()}
	 *
	 * @return list<Post|RemotePost>
	 */
	public static function visiblePosts(array $posts, ?array $followed): array
	{
		if ($followed === null) {
			return $posts;
		}

		return array_values(array_filter(
			$posts,
			static fn (Post|RemotePost $post): bool => !self::isHiddenReply($post, $followed),
		));
	}

	/**
	 * Whether a timeline row is a reply the `followed` mode must drop: a
	 * reply (or a boost of one) whose content author is not in the viewer's
	 * followed set. Non-reply rows are never hidden by this check.
	 *
	 * @param array<string, true> $followed ids from {@see followedSet()}
	 */
	public static function isHiddenReply(Post|RemotePost|TimelineEntry $row, array $followed): bool
	{
		if ($row instanceof Post) {
			return $row->replyParentRef() !== null && !isset($followed[$row->authorId]);
		}

		if ($row instanceof RemotePost) {
			return $row->inReplyToId !== null
				&& !isset($followed[$row->objectAuthorId ?? $row->actorId]);
		}

		return $row->inReplyToId !== null
			&& !isset($followed[$row->objectAuthorId ?? $row->authorId]);
	}
}
