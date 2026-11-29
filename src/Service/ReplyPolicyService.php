<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\ReplyRule;
use AlohaSocial\Core\Domain\Timeline\AccountListNotFoundException;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;

use function count;
use function implode;
use function in_array;
use function is_string;
use function str_ends_with;
use function strlen;
use function substr;

/**
 * Who may reply to a post, on both sides of the federation boundary.
 *
 * A local post carries the author's {@see ReplyRule}; this service turns the
 * rule into a stored string, a snapshot of grantees for the wire, and the
 * allow/deny answer for a local or a remote replier. A remote post carries
 * the origin's `interactionPolicy.canReply` as a {@see \AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy};
 * this service answers whether one local account may reply to it.
 *
 * Every dependency is optional so a minimal assembly (tests, tools) still
 * gets the `everyone`/`nobody`/`mentioned` parts; the parts that need a graph
 * simply match nobody when their service is absent.
 */
final class ReplyPolicyService
{
	/**
	 * The most grantees a snapshot keeps; a longer list is cut, never widened.
	 */
	private const MAX_GRANTEES = 200;

	public function __construct(
		private readonly ActivityFactory $activities,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?FollowerService $followerService = null,
		private readonly ?FollowingService $followingService = null,
		private readonly ?AccountListService $accountLists = null,
	) {
	}

	/**
	 * The stored form of the rule the author asked for.
	 *
	 * Syntactic normalization lives in {@see ReplyRule}; this adds the one
	 * check only the instance can make: a `list:<id>` part counts only when
	 * the list exists and belongs to the author. A rule that named nothing
	 * else collapses to `nobody`, because silently widening a restriction the
	 * author asked for is worse than refusing everyone.
	 */
	public function ruleForAuthor(string $authorId, ?string $rawRule): string
	{
		$normalized = ReplyRule::forAuthor($rawRule);
		if ($normalized === ReplyRule::NOBODY || $normalized === ReplyRule::EVERYONE) {
			return $normalized;
		}

		$kept = [];
		foreach (ReplyRule::partsOf($normalized) as $part) {
			if (ReplyRule::isListPart($part) && !$this->ownsList($authorId, $part)) {
				continue;
			}

			$kept[] = $part;
		}

		return $kept === [] ? ReplyRule::NOBODY : implode(',', $kept);
	}

	/**
	 * Whether the `list:<id>` part names a list the author owns.
	 */
	private function ownsList(string $authorId, string $part): bool
	{
		if ($this->accountLists === null) {
			return false;
		}

		$listId = substr($part, strlen(ReplyRule::LIST_PREFIX));
		try {
			$this->accountLists->find($authorId, $listId);
		} catch (AccountListNotFoundException) {
			return false;
		}

		return true;
	}

	/**
	 * The snapshot of who the rule admits right now, for the wire form.
	 *
	 * The author's own actor id always leads the list: the author may always
	 * reply, and publishing that keeps remote readers from locking the author
	 * out of their own thread. Collection parts publish the author's
	 * `followers`/`following` collection urls — the same shape GoToSocial and
	 * Mastodon emit — while `mentioned` and `list:` parts resolve to concrete
	 * actor ids because a remote reader cannot evaluate them otherwise.
	 *
	 * @param list<string> $mentionActorIds remote actor ids the post mentions
	 *
	 * @return list<string>
	 */
	public function grantees(string $authorId, string $rule, array $mentionActorIds = []): array
	{
		$grantees = [$this->activities->actorId($authorId)];

		foreach (ReplyRule::partsOf(ReplyRule::fromStored($rule)->rule) as $part) {
			if (count($grantees) >= self::MAX_GRANTEES) {
				break;
			}

			$add = match (true) {
				$part === ReplyRule::FOLLOWERS => [$this->activities->followersId($authorId)],
				$part === ReplyRule::FOLLOWING => [$this->activities->followingId($authorId)],
				$part === ReplyRule::MENTIONED => $mentionActorIds,
				ReplyRule::isListPart($part) => $this->listMemberActorIds($authorId, $part),
				default => [],
			};

			foreach ($add as $grantee) {
				if (is_string($grantee) && $grantee !== '' && !in_array($grantee, $grantees, true)) {
					$grantees[] = $grantee;
					if (count($grantees) >= self::MAX_GRANTEES) {
						break 2;
					}
				}
			}
		}

		return $grantees;
	}

	/**
	 * The actor ids of one of the author's lists, for the grantee snapshot.
	 *
	 * @return list<string>
	 */
	private function listMemberActorIds(string $authorId, string $part): array
	{
		if ($this->accountLists === null) {
			return [];
		}

		$listId = substr($part, strlen(ReplyRule::LIST_PREFIX));
		try {
			$memberIds = $this->accountLists->memberIds($authorId, $listId);
		} catch (AccountListNotFoundException) {
			return [];
		}

		$actorIds = [];
		foreach ($memberIds as $memberId) {
			$actorIds[] = $this->activities->actorId($memberId);
		}

		return $actorIds;
	}

	/**
	 * Whether the local account may reply to the post.
	 *
	 * The author always may; every other account needs one matching part.
	 */
	public function allowsLocalReply(Post $post, string $localUserId): bool
	{
		if ($localUserId === $post->authorId) {
			return true;
		}

		$rule = ReplyRule::fromStored($post->replyRule);
		if (!$rule->isRestricted()) {
			return true;
		}

		foreach ($rule->parts() as $part) {
			if ($this->localPartAdmits($post, $localUserId, $part)) {
				return true;
			}
		}

		return false;
	}

	private function localPartAdmits(Post $post, string $localUserId, string $part): bool
	{
		return match (true) {
			$part === ReplyRule::FOLLOWERS => $this->relationships?->isLocalFollower($localUserId, $post->authorId) === true,
			$part === ReplyRule::FOLLOWING => $this->authorFollowsLocal($post->authorId, $localUserId),
			$part === ReplyRule::MENTIONED => in_array(
				$this->activities->actorId($localUserId),
				$post->mentionActorIds,
				true,
			),
			ReplyRule::isListPart($part) => $this->localUserInList($post->authorId, $localUserId, $part),
			default => false,
		};
	}

	/**
	 * Whether the post's author follows the local account, through whichever
	 * edge kind the target needs: a local follow for a local target is not a
	 * thing, so this only answers for completeness — the author is local and
	 * the replier is local, which is exactly `localFollowingUserIds`.
	 */
	private function authorFollowsLocal(string $authorId, string $localUserId): bool
	{
		if ($this->relationships === null) {
			return false;
		}

		foreach ($this->relationships->localFollowingUserIds($authorId) as $followedId) {
			if ($followedId === $localUserId) {
				return true;
			}
		}

		return false;
	}

	private function localUserInList(string $authorId, string $localUserId, string $part): bool
	{
		if ($this->accountLists === null) {
			return false;
		}

		$listId = substr($part, strlen(ReplyRule::LIST_PREFIX));
		try {
			$memberIds = $this->accountLists->memberIds($authorId, $listId);
		} catch (AccountListNotFoundException) {
			return false;
		}

		return in_array($localUserId, $memberIds, true);
	}

	/**
	 * Whether the remote actor may reply to the local post.
	 *
	 * Remote replies arrive signed; the actor id is the verified signer, so
	 * matching it against the rule's parts is the whole check.
	 */
	public function allowsRemoteReply(Post $post, string $remoteActorId): bool
	{
		$rule = ReplyRule::fromStored($post->replyRule);
		if (!$rule->isRestricted()) {
			return true;
		}

		// A remote actor can only ever be the author through a same-instance
		// URL; the check costs nothing and keeps the rule total.
		if ($remoteActorId === $this->activities->actorId($post->authorId)) {
			return true;
		}

		foreach ($rule->parts() as $part) {
			if ($this->remotePartAdmits($post, $remoteActorId, $part)) {
				return true;
			}
		}

		return false;
	}

	private function remotePartAdmits(Post $post, string $remoteActorId, string $part): bool
	{
		return match (true) {
			$part === ReplyRule::FOLLOWERS => $this->followerService?->isAcceptedFollower($post->authorId, $remoteActorId) === true,
			$part === ReplyRule::FOLLOWING => $this->authorFollowsRemote($post->authorId, $remoteActorId),
			$part === ReplyRule::MENTIONED => in_array($remoteActorId, $post->mentionActorIds, true),
			ReplyRule::isListPart($part) => $this->remoteActorInList($post->authorId, $remoteActorId, $part),
			default => false,
		};
	}

	/**
	 * Whether the local author has an accepted follow edge to the remote actor.
	 */
	private function authorFollowsRemote(string $authorId, string $remoteActorId): bool
	{
		if ($this->followingService === null) {
			return false;
		}

		return $this->followingService->find($authorId, $remoteActorId)?->state === FollowState::Accepted;
	}

	private function remoteActorInList(string $authorId, string $remoteActorId, string $part): bool
	{
		if ($this->accountLists === null) {
			return false;
		}

		$listId = substr($part, strlen(ReplyRule::LIST_PREFIX));
		try {
			$memberIds = $this->accountLists->memberIds($authorId, $listId);
		} catch (AccountListNotFoundException) {
			return false;
		}

		foreach ($memberIds as $memberId) {
			if ($this->activities->actorId($memberId) === $remoteActorId) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the local account may reply to a remote post.
	 *
	 * The remote `interactionPolicy.canReply` grants through `automaticApproval`
	 * only: entries naming the public collection, an actor id, or one of the
	 * author's `followers`/`following` collections. `manualApproval` needs an
	 * answer this core cannot give, so it grants nothing. A post with no
	 * policy at all stays replyable — the absence of a restriction is not a
	 * restriction — while a policy that names nobody grants nothing.
	 */
	public function allowsRemoteParentReply(RemotePost $parent, string $localUserId): bool
	{
		$policy = $parent->replyPolicy;
		if ($policy === null) {
			return true;
		}

		$localActorId = $this->activities->actorId($localUserId);

		foreach ($policy->automaticApproval as $entry) {
			// An entry naming the remote author grants only that author, who
			// is never the local replier; comparing it here would widen the
			// policy to everyone.
			if ($entry === ActivityFactory::PUBLIC_COLLECTION || $entry === $localActorId) {
				return true;
			}

			if (str_ends_with($entry, '/followers')
				&& $this->localUserFollows($localUserId, substr($entry, 0, -strlen('/followers')))
			) {
				return true;
			}

			if (str_ends_with($entry, '/following')
				&& $this->localUserFollowedBy($localUserId, substr($entry, 0, -strlen('/following')))
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the local account follows the actor or account the entry names.
	 */
	private function localUserFollows(string $localUserId, string $target): bool
	{
		$accountId = $this->relationships?->accountIdForActor($target) ?? $target;
		if ($accountId !== $target) {
			return $this->relationships?->isLocalFollower($localUserId, $accountId) === true;
		}

		return $this->followingService?->find($localUserId, $target)?->state === FollowState::Accepted;
	}

	/**
	 * Whether the actor or account the entry names follows the local account.
	 */
	private function localUserFollowedBy(string $localUserId, string $follower): bool
	{
		$accountId = $this->relationships?->accountIdForActor($follower) ?? $follower;
		if ($accountId !== $follower) {
			return $this->relationships?->isLocalFollower($accountId, $localUserId) === true;
		}

		return $this->followerService?->isAcceptedFollower($localUserId, $follower) === true;
	}

	/**
	 * What a refusal says, shared by the API error and the inbox log.
	 */
	public function describe(string $rule): string
	{
		return ReplyRule::fromStored($rule)->describe();
	}

	/**
	 * The refusal for a remote parent whose policy cannot be expressed as a
	 * local rule string.
	 */
	public function describeRemote(): string
	{
		return 'The author of this post does not allow replies from your account.';
	}
}
