<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\InteractionDelivery;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteAudienceRefresher;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\UnknownActorException;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityStreams;
use AlohaSocial\Core\Service\Federation\RemoteEmoji;
use AlohaSocial\Core\Service\Federation\RemoteInteractionEventFactory;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function array_filter;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function rawurldecode;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Federated Like and EmojiReact in both directions.
 *
 * The design decisions live here:
 *
 * - **Identity, not activity ids.** A reaction is keyed by (subject, object,
 *   kind, emoji). A peer's retransmission with a fresh activity id is still
 *   the same reaction, and an Undo removes it by the same key.
 * - **A local favourite is not a remote delivery.** A like/unlike is stored
 *   before anything is queued, so the local view is immediate and survives a
 *   failing or dead-lettered delivery; the queue owns retries.
 * - **Likes and emoji are separate counts.** An EmojiReact never increments
 *   the like count, and a like never becomes an emoji row.
 * - **Authorization is the post's audience, not the sender's claim.** Inbound
 *   reactions need a live local post, the author's block check and the same
 *   visibility rule a reader needs (direct posts are never reacted to).
 * - **Reactions are never mirrored to a remote object we cannot verify.**
 *   Outbound targets must be a stored remote post whose author the local
 *   account follows. The inbox is resolved live at write time — resolver,
 *   then actor fetch — with the stored follow edge only as a fallback
 *   when no live source answers, so a Like and a reply to the same post
 *   always agree on the target (see RemoteReactionReplyParityTest).
 */
final class ReactionService
{
	public function __construct(
		private readonly PostRepository $posts,
		private readonly FavouriteRepository $favourites,
		private readonly ReactionRepository $reactions,
		private readonly FollowerRepository $followers,
		private readonly FollowingRepository $following,
		private readonly BlockRepository $blocks,
		private readonly ActivityFactory $activities,
		private readonly JobQueue $queue,
		private readonly Clock $clock,
		private readonly ?NotificationService $notifications = null,
		private readonly ?MuteRepository $mutes = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
		private readonly ?RemoteActorFetcher $remoteActors = null,
		private readonly ?ActorInboxResolver $actorInboxes = null,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?RemoteEngagementTotalsStore $engagementTotals = null,
		private readonly ?EventBroker $events = null,
		private readonly ?InteractionDeliveryRepository $interactionDeliveries = null,
		private readonly ?UserPreferenceService $userPreferences = null,
		private readonly ?ModerationPolicy $moderation = null,
		private readonly ?RemoteAudienceRefresher $remoteAudienceRefresher = null,
	) {
	}

	/**
	 * Stores a verified inbound Like on a local post.
	 *
	 * @param array<string, mixed> $activity
	 *
	 * @throws InboxRejectedException when the object is unknown, unauthorized or the author blocks the actor
	 */
	public function receiveLike(RemoteActor $actor, array $activity): void
	{
		// Misskey and forks encode an emoji reaction as a Like carrying
		// `_misskey_reaction`; it is an Emoji reaction, not a favourite, so
		// the counts stay separate.
		$misskey = RemoteEmoji::misskeyReaction($activity);
		if ($misskey !== null) {
			$this->storeInbound($actor, $activity, ReactionKind::Emoji, $misskey['emoji'], $misskey['icon_url']);

			return;
		}

		$this->storeInbound($actor, $activity, ReactionKind::Like, null, null);
	}

	/**
	 * Stores a verified inbound EmojiReact on a local post.
	 *
	 * @param array<string, mixed> $activity
	 *
	 * @throws InboxRejectedException when the emoji, the object, the audience or the block check refuses it
	 */
	public function receiveEmojiReact(RemoteActor $actor, array $activity): void
	{
		$emoji = RemoteEmoji::fromActivity($activity);

		$this->storeInbound($actor, $activity, ReactionKind::Emoji, $emoji['emoji'], $emoji['icon_url']);
	}

	/**
	 * @param array<string, mixed>|string $object the embedded Like or its id
	 *
	 * @throws InboxRejectedException
	 */
	public function undoLike(RemoteActor $actor, array|string $object): void
	{
		// An Undo of a Misskey-style reaction still names the Like type; the
		// stored row is an Emoji reaction. Rows written before this mapping
		// existed are plain Likes, so a kind mismatch falls back to Like.
		if (is_array($object) && RemoteEmoji::misskeyReaction($object) !== null) {
			try {
				$this->undo($actor, $object, ReactionKind::Emoji);

				return;
			} catch (InboxRejectedException $exception) {
				if ($exception->reason !== 'invalid_activity') {
					throw $exception;
				}
			}
		}

		$this->undo($actor, $object, ReactionKind::Like);
	}

	/**
	 * @param array<string, mixed>|string $object the embedded EmojiReact or its id
	 *
	 * @throws InboxRejectedException
	 */
	public function undoEmojiReact(RemoteActor $actor, array|string $object): void
	{
		$this->undo($actor, $object, ReactionKind::Emoji);
	}

	/**
	 * Handles an Undo whose object is only an activity id.
	 *
	 * @return bool whether a stored reaction matched; false lets the caller try
	 *              the Announce interpretation of the same id
	 *
	 * @throws InboxRejectedException when the id belongs to another actor
	 */
	public function undoByActivityId(RemoteActor $actor, string $activityId): bool
	{
		$stored = $this->reactions->findByActivityId(trim($activityId));
		if ($stored === null) {
			return false;
		}

		if ($stored->direction !== ReactionDirection::In || $stored->subjectId !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'An actor may only undo its own reaction.',
			);
		}

		$this->write(function () use ($stored, $actor): bool {
			$removed = $this->reactions->remove(
				ReactionDirection::In,
				$stored->subjectId,
				$stored->objectId,
				$stored->kind,
				$stored->emoji,
			);

			if ($removed) {
				$this->publishLocalInteractionRemoval($stored, $actor);
			}

			return $removed;
		});

		return true;
	}

	/**
	 * The neutral interaction projection of one local post.
	 *
	 * `favourites_count` is local favourites plus inbound remote likes; emoji
	 * reactions have their own list and never inflate it. An emoji's stored
	 * icon URL is not returned: the core does not vouch for a remote image.
	 *
	 * @return array<string, mixed>
	 */
	public function interactionsFor(Post $post, ?string $viewerId): array
	{
		$counts = $this->inboundCounts([$post->id])[$post->id];
		$hidden = $this->countsHidden($viewerId);

		$emoji = [];
		foreach ($counts['emojis'] as $value => $total) {
			$emoji[] = ['emoji' => $value, 'count' => $hidden ? 0 : $total];
		}

		return [
			'favourites_count' => $hidden
				? 0
				: $this->favourites->countForPost($post->id) + $counts['likes'],
			'emoji_reactions' => $emoji,
			'viewer' => [
				'favourited' => $viewerId !== null && $this->favourites->exists($viewerId, $post->id),
				'reactions' => [],
			],
		];
	}

	/**
	 * The favourite count a Mastodon status shows: local favourites plus
	 * inbound remote likes, never emoji reactions.
	 */
	public function favouritesCountFor(Post $post): int
	{
		$counts = $this->inboundCounts([$post->id])[$post->id];

		return $this->favourites->countForPost($post->id) + $counts['likes'];
	}

	/**
	 * @param list<string> $postIds
	 *
	 * @return array<string, int>
	 */
	public function favouritesCountsForPosts(array $postIds): array
	{
		$counts = $this->inboundCounts($postIds);
		$result = $this->favourites->countsForPosts($postIds);
		foreach ($result as $postId => $local) {
			$result[$postId] = $local + ($counts[$postId]['likes'] ?? 0);
		}

		return $result;
	}

	/**
	 * The stored remote post a local account may react to.
	 *
	 * @throws ReactionException when the post is unknown, its author is not
	 *                           followed or either account has blocked the other
	 */
	public function remotePostFor(string $userId, string $objectId): RemotePost
	{
		return $this->findRemotePost($userId, $objectId, false);
	}

	/**
	 * Resolve a post only to remove local reaction state after a follow or block
	 * edge has changed. Cleanup never contacts an actor that has blocked this
	 * account, or an actor the local account has blocked.
	 */
	private function remotePostForUndo(string $userId, string $objectId): RemotePost
	{
		return $this->findRemotePost($userId, $objectId, true);
	}

	private function findRemotePost(string $userId, string $objectId, bool $allowRelationlessCleanup): RemotePost
	{
		$objectId = trim($objectId);
		if ($objectId === '' || $this->remotePosts === null) {
			throw new ReactionException('remote_post_not_found', 'Remote post not found.');
		}

		$post = $this->remotePosts->findPostByObjectId($objectId);
		if ($post === null || $post->deletedAt !== null) {
			throw new ReactionException('remote_post_not_found', 'Remote post not found.');
		}

		if (!$allowRelationlessCleanup) {
			if ($this->blocks->findByActor($userId, $post->actorId) !== null) {
				throw new ReactionException('blocked_actor', 'This actor is blocked.');
			}
			if ($this->inboundBlocks?->isBlocked($userId, $post->actorId) === true) {
				throw new ReactionException('blocked_actor', 'This remote actor has blocked this account.');
			}

			if ($post->audience === Visibility::Direct) {
				throw new ReactionException('remote_post_not_found', 'Remote post not found.');
			}

			$followed = $this->following->find($userId, $post->actorId);
			$acceptedFollow = $followed !== null && $followed->state === FollowState::Accepted;
			$isPublic = $post->audience === Visibility::Public || $post->audience === Visibility::Unlisted;
			// Legacy rows have no stored audience. Keep the old follow gate for
			// them instead of guessing that an unclassified object is public.
			$isFollowOnly = $post->audience === Visibility::Followers || $post->audience === null;

			if (!$isPublic && !($isFollowOnly && $acceptedFollow)) {
				$post = $this->refreshAudienceOnce($objectId, $post) ?? $post;
				$followed = $this->following->find($userId, $post->actorId);
				$acceptedFollow = $followed !== null && $followed->state === FollowState::Accepted;
				$isPublic = $post->audience === Visibility::Public || $post->audience === Visibility::Unlisted;
				$isFollowOnly = $post->audience === Visibility::Followers || $post->audience === null;

				if (!$isPublic && !($isFollowOnly && $acceptedFollow)) {
					throw new ReactionException(
						'remote_post_not_followed',
						'Follow the author before reacting to this post.',
					);
				}
			}
		}

		return $post;
	}

	/**
	 * One audience re-check for a stored row whose audience was never
	 * recorded. Only `NULL` rows qualify — a known followers or direct
	 * audience is a decision, not missing data. The refreshed row is
	 * returned so the caller re-evaluates the policy against it; any
	 * failure keeps the original row and the fail-closed refusal.
	 */
	private function refreshAudienceOnce(string $objectId, RemotePost $post): ?RemotePost
	{
		if ($post->audience !== null || $this->remoteAudienceRefresher === null || $this->remotePosts === null) {
			return null;
		}

		try {
			$this->remoteAudienceRefresher->refreshAudience($objectId);
		} catch (\Throwable) {
			return null;
		}

		$refreshed = $this->remotePosts->findPostByObjectId($objectId);

		return $refreshed !== null && $refreshed->deletedAt === null ? $refreshed : null;
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws ReactionException
	 */
	public function likeRemote(string $userId, string $objectId): array
	{
		$post = $this->remotePostFor($userId, $objectId);
		$existing = $this->reactions->find(
			ReactionDirection::Out,
			$userId,
			$post->objectId,
			ReactionKind::Like,
			null,
		);
		// Resolve the inbox before writing so an unreachable actor leaves no
		// local reaction the peer never saw; an idempotent retry skips the
		// fetch entirely.
		$inbox = $existing === null && $this->mayDeliverRemoteInteraction($userId, $post->actorId)
			? $this->remoteInbox($userId, $post->actorId)
			: null;
		$reaction = new Reaction(
			direction: ReactionDirection::Out,
			subjectId: $userId,
			objectId: $post->objectId,
			localPostId: null,
			kind: ReactionKind::Like,
			emoji: null,
			iconUrl: null,
			// Each lifecycle gets its own activity id: a Like→Undo→Like
			// sequence must not look like a retransmission to the peer's
			// replay log. The raw clock keeps sub-second toggles distinct.
			activityId: $this->activities->likeId($userId, $post->objectId, $this->clock->now()),
			createdAt: $this->now(),
		);

		try {
			$this->write(function () use ($reaction, $inbox, $userId, $post): void {
				$this->insertOutbound($reaction);
				if ($inbox !== null) {
					$this->pushDelivery(
						$userId,
						$post->actorId,
						$post->objectId,
						$inbox,
						$this->activities->like($userId, $post->objectId, $reaction->activityId),
						$this->interactionGuard($userId, $post->objectId, 'like', null, $reaction->activityId, 'add'),
					);
				}
			});
		} catch (DatabaseException $exception) {
			// The unique key is the identity: a concurrent like won the race.
			// The read runs after the rollback so it works on every driver.
			if ($this->reactions->find(
				ReactionDirection::Out,
				$userId,
				$post->objectId,
				ReactionKind::Like,
				null,
			) === null) {
				throw $exception;
			}
		}

		return $this->remoteInteractionsFor($userId, $post);
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws ReactionException
	 */
	public function unlikeRemote(string $userId, string $objectId): array
	{
		$post = $this->remotePostForUndo($userId, $objectId);
		$stored = $this->reactions->find(
			ReactionDirection::Out,
			$userId,
			$post->objectId,
			ReactionKind::Like,
			null,
		);
		if ($stored === null) {
			return $this->remoteInteractionsFor($userId, $post);
		}

		// A failed Undo must leave the local like in place so a retry can
		// still reach the peer, so the inbox resolves before the row goes.
		$inbox = $this->mayDeliverRemoteInteraction($userId, $post->actorId)
			? $this->remoteInbox($userId, $post->actorId)
			: null;
		$this->write(function () use ($userId, $post, $inbox, $stored): void {
			$removed = $this->reactions->remove(
				ReactionDirection::Out,
				$userId,
				$post->objectId,
				ReactionKind::Like,
				null,
			);

			if ($removed && $inbox !== null) {
				$this->pushDelivery(
					$userId,
					$post->actorId,
					$post->objectId,
					$inbox,
					$this->activities->undoLike($userId, $post->objectId, $stored->activityId),
					$this->interactionGuard($userId, $post->objectId, 'like', null, $stored->activityId, 'undo'),
				);
			}
		});

		return $this->remoteInteractionsFor($userId, $post);
	}

	/** @return array<string, mixed> */
	public function boostRemote(string $userId, string $objectId): array
	{
		$post = $this->remotePostFor($userId, $objectId);
		$existing = $this->reactions->find(
			ReactionDirection::Out,
			$userId,
			$post->objectId,
			ReactionKind::Boost,
			null,
		);
		$inbox = $existing === null && $this->mayDeliverRemoteInteraction($userId, $post->actorId)
			? $this->remoteInbox($userId, $post->actorId)
			: null;
		$createdAt = $this->now();
		$reaction = new Reaction(
			direction: ReactionDirection::Out,
			subjectId: $userId,
			objectId: $post->objectId,
			localPostId: null,
			kind: ReactionKind::Boost,
			emoji: null,
			iconUrl: null,
			activityId: $this->activities->remoteBoostId($userId, $post->objectId, $createdAt),
			createdAt: $createdAt,
		);

		try {
			$this->write(function () use ($reaction, $inbox, $userId, $post): void {
				$this->insertOutbound($reaction);
				if ($inbox !== null) {
					$this->pushDelivery(
						$userId,
						$post->actorId,
						$post->objectId,
						$inbox,
						$this->activities->announceRemote($userId, $post->objectId, $reaction->activityId),
						$this->interactionGuard($userId, $post->objectId, 'boost', null, $reaction->activityId, 'add'),
					);
				}
			});
		} catch (DatabaseException $exception) {
			if ($this->reactions->find(
				ReactionDirection::Out,
				$userId,
				$post->objectId,
				ReactionKind::Boost,
				null,
			) === null) {
				throw $exception;
			}
		}

		return $this->remoteInteractionsFor($userId, $post);
	}

	/** @return array<string, mixed> */
	public function unboostRemote(string $userId, string $objectId): array
	{
		$post = $this->remotePostForUndo($userId, $objectId);
		$stored = $this->reactions->find(ReactionDirection::Out, $userId, $post->objectId, ReactionKind::Boost, null);
		if ($stored === null) {
			return $this->remoteInteractionsFor($userId, $post);
		}

		$inbox = $this->mayDeliverRemoteInteraction($userId, $post->actorId)
			? $this->remoteInbox($userId, $post->actorId)
			: null;
		$this->write(function () use ($userId, $post, $inbox, $stored): void {
			$removed = $this->reactions->remove(ReactionDirection::Out, $userId, $post->objectId, ReactionKind::Boost, null);

			if ($removed && $inbox !== null) {
				$this->pushDelivery(
					$userId,
					$post->actorId,
					$post->objectId,
					$inbox,
					$this->activities->undoRemoteAnnounce($userId, $post->objectId, $stored->activityId),
					$this->interactionGuard($userId, $post->objectId, 'boost', null, $stored->activityId, 'undo'),
				);
			}
		});

		return $this->remoteInteractionsFor($userId, $post);
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws ReactionException
	 */
	public function reactToRemote(string $userId, string $objectId, string $emoji): array
	{
		$post = $this->remotePostFor($userId, $objectId);
		$emoji = RemoteEmoji::forOutbound($emoji);
		$existing = $this->reactions->find(
			ReactionDirection::Out,
			$userId,
			$post->objectId,
			ReactionKind::Emoji,
			$emoji,
		);
		$inbox = $existing === null && $this->mayDeliverRemoteInteraction($userId, $post->actorId)
			? $this->remoteInbox($userId, $post->actorId)
			: null;
		$reaction = new Reaction(
			direction: ReactionDirection::Out,
			subjectId: $userId,
			objectId: $post->objectId,
			localPostId: null,
			kind: ReactionKind::Emoji,
			emoji: $emoji,
			iconUrl: null,
			activityId: $this->activities->reactionId($userId, $post->objectId, $emoji, $this->clock->now()),
			createdAt: $this->now(),
		);

		try {
			$this->write(function () use ($reaction, $inbox, $userId, $post, $emoji): void {
				$this->insertOutbound($reaction);
				if ($inbox !== null) {
					$this->pushDelivery(
						$userId,
						$post->actorId,
						$post->objectId,
						$inbox,
						$this->activities->emojiReact($userId, $post->objectId, $emoji, $reaction->activityId),
						$this->interactionGuard($userId, $post->objectId, 'emoji', $emoji, $reaction->activityId, 'add'),
					);
				}
			});
		} catch (DatabaseException $exception) {
			if ($this->reactions->find(
				ReactionDirection::Out,
				$userId,
				$post->objectId,
				ReactionKind::Emoji,
				$emoji,
			) === null) {
				throw $exception;
			}
		}

		return $this->remoteInteractionsFor($userId, $post);
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws ReactionException
	 */
	public function unreactFromRemote(string $userId, string $objectId, string $emoji): array
	{
		$post = $this->remotePostForUndo($userId, $objectId);
		$emoji = RemoteEmoji::forOutbound($emoji);
		$stored = $this->reactions->find(
			ReactionDirection::Out,
			$userId,
			$post->objectId,
			ReactionKind::Emoji,
			$emoji,
		);
		if ($stored === null) {
			return $this->remoteInteractionsFor($userId, $post);
		}

		$inbox = $this->mayDeliverRemoteInteraction($userId, $post->actorId)
			? $this->remoteInbox($userId, $post->actorId)
			: null;
		$this->write(function () use ($userId, $post, $emoji, $inbox, $stored): void {
			$removed = $this->reactions->remove(
				ReactionDirection::Out,
				$userId,
				$post->objectId,
				ReactionKind::Emoji,
				$emoji,
			);

			if ($removed && $inbox !== null) {
				$this->pushDelivery(
					$userId,
					$post->actorId,
					$post->objectId,
					$inbox,
					$this->activities->undoEmojiReact($userId, $post->objectId, $emoji, $stored->activityId),
					$this->interactionGuard($userId, $post->objectId, 'emoji', $emoji, $stored->activityId, 'undo'),
				);
			}
		});

		return $this->remoteInteractionsFor($userId, $post);
	}

	/**
	 * The interaction projection of one remote post for one viewer.
	 *
	 * A remote post has no trusted total: the core only knows what its local
	 * accounts sent plus the remote Announce rows it stored, so the counts
	 * are the observed engagement across all local accounts and announcing
	 * remote actors — a lower bound, never the peer's reported total. The
	 * `viewer` key carries the requesting account's own state separately, so
	 * a viewer toggle never masquerades as a count.
	 *
	 * @return array<string, mixed>
	 */
	public function remoteInteractionsFor(string $userId, RemotePost $post): array
	{
		return $this->remoteInteractionsForObjects($userId, [$post->objectId])[$post->objectId];
	}

	/**
	 * The interaction projection of several remote posts for one viewer.
	 *
	 * Same contract as {@see remoteInteractionsFor()}, keyed by object id and
	 * hydrated in a fixed number of repository reads instead of one read set
	 * per object, so a timeline page does not pay an N+1.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, array<string, mixed>> every requested object id
	 */
	public function remoteInteractionsForObjects(string $userId, array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_filter(
			$objectIds,
			static fn (mixed $objectId): bool => is_string($objectId) && $objectId !== '',
		)));
		if ($objectIds === []) {
			return [];
		}

		$rows = $this->reactions->forSubject(
			ReactionDirection::Out,
			$userId,
			$objectIds,
		);
		$observed = $this->remoteCountsForObjects($objectIds);
		$reported = $this->reportedCountsFor($objectIds);
		$emojiCounts = $this->reactions->emojiCountsForObjects(ReactionDirection::Out, $objectIds);
		$hidden = $this->countsHidden($userId);

		$result = [];
		foreach ($objectIds as $objectId) {
			$favourited = false;
			$reblogged = false;
			$viewerEmoji = [];
			foreach ($rows[$objectId] ?? [] as $row) {
				if ($row->kind === ReactionKind::Like) {
					$favourited = true;
					continue;
				}
				if ($row->kind === ReactionKind::Boost) {
					$reblogged = true;
					continue;
				}

				$viewerEmoji[] = $row->emojiKey();
			}

			$emoji = [];
			foreach ($emojiCounts[$objectId] ?? [] as $value => $total) {
				$emoji[] = ['emoji' => $value, 'count' => $hidden ? 0 : $total];
			}

			$result[$objectId] = [
				'favourites_count' => $hidden ? 0 : $observed[$objectId]['likes'],
				'reblogs_count' => $hidden ? 0 : $observed[$objectId]['boosts'],
				'emoji_reactions' => $emoji,
				// The peer's own totals, when a scheduled refresh cached
				// them; null when the core has no reported answer, so a
				// reader never mistakes observed-only for the peer's total.
				'reported_counts' => $reported[$objectId] ?? null,
				'viewer' => [
					'favourited' => $favourited,
					'reblogged' => $reblogged,
					'reactions' => $viewerEmoji,
				],
			];
		}

		return $result;
	}

	/**
	 * Observed outbound engagement stored for one remote object.
	 *
	 * These are counts over local accounts' stored reactions plus remote
	 * actors' stored Announce rows — the remote side's own reported totals
	 * are not tracked, so the numbers are a lower bound, never the peer's
	 * total.
	 *
	 * @return array{likes: int, boosts: int}
	 */
	public function remoteCountsFor(string $objectId): array
	{
		return $this->remoteCountsForObjects([$objectId])[$objectId];
	}

	/**
	 * Observed outbound engagement for several remote objects in one read set.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, array{likes: int, boosts: int}> every requested
	 *         object id, zero when unknown
	 */
	public function remoteCountsForObjects(array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_filter(
			$objectIds,
			static fn (mixed $objectId): bool => is_string($objectId) && $objectId !== '',
		)));
		if ($objectIds === []) {
			return [];
		}

		$likes = $this->reactions->countsForObjects(ReactionDirection::Out, $objectIds, ReactionKind::Like);
		$boosts = $this->reactions->countsForObjects(ReactionDirection::Out, $objectIds, ReactionKind::Boost);
		// A remote actor's Announce of a remote object is stored as a boost
		// row keyed by the announced object id; it is engagement this
		// instance observed, disjoint from local accounts' outbound boosts.
		$announced = $this->remotePosts?->boostCountsForObjects($objectIds) ?? [];

		$result = [];
		foreach ($objectIds as $objectId) {
			$result[$objectId] = [
				'likes' => $likes[$objectId] ?? 0,
				'boosts' => ($boosts[$objectId] ?? 0) + ($announced[$objectId] ?? 0),
			];
		}

		return $result;
	}

	/**
	 * The peer-reported totals cached for several remote objects.
	 *
	 * Reads only the bounded store — never the network — so the engagement
	 * projection stays a fixed set of repository reads. A missing row, or a
	 * store that was never wired, yields no entry: unknown, not zero.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, array{likes: ?int, boosts: ?int, fetched_at: string, stale: bool}>
	 */
	private function reportedCountsFor(array $objectIds): array
	{
		if ($this->engagementTotals === null) {
			return [];
		}

		$now = $this->now();
		$reported = [];
		foreach ($this->engagementTotals->findMany($objectIds) as $objectId => $totals) {
			$reported[$objectId] = [
				'likes' => $totals->likes,
				'boosts' => $totals->boosts,
				'fetched_at' => Time::format($totals->fetchedAt),
				'stale' => $totals->isStale($now),
			];
		}

		return $reported;
	}

	/**
	 * Publishes the interaction event for a removed inbound reaction.
	 *
	 * The stored object id is the post's ActivityPub URL, so the local post
	 * is resolved back through the same parser the inbound path used; a post
	 * deleted since stays silent rather than addressing a gone status.
	 */
	private function publishLocalInteractionRemoval(Reaction $stored, RemoteActor $actor): void
	{
		$post = $this->localPostFor($stored->objectId);
		if ($post === null) {
			return;
		}

		$this->publishLocalInteraction(
			$post,
			$actor,
			$stored->kind === ReactionKind::Like
				? RemoteInteractionEventFactory::KIND_LIKE
				: RemoteInteractionEventFactory::KIND_EMOJI,
			true,
			$stored->emoji,
			$this->now(),
		);
	}

	/**
	 * Publishes one `status.interaction` draft for a remote actor's action on
	 * a local post, inside the caller's transaction when one is open.
	 *
	 * Recipients are the post author plus the local accounts following them —
	 * the same audience the post's own lifecycle events use — minus anyone
	 * who personally hid the acting domain, so the payload never names an
	 * actor its reader chose not to see.
	 */
	private function publishLocalInteraction(
		Post $post,
		RemoteActor $actor,
		string $kind,
		bool $removed,
		?string $emoji,
		DateTimeImmutable $occurredAt,
	): void {
		$broker = $this->events;
		if ($broker === null) {
			return;
		}

		$recipients = [$post->authorId];
		foreach ($this->followers->localUserIdsFollowedBy($this->activities->actorId($post->authorId)) as $followerId) {
			$recipients[] = $followerId;
		}
		$recipients = array_values(array_unique(array_filter(
			$recipients,
			fn (string $userId): bool => !$this->domainHiddenFor($userId, $actor->actorId),
		)));

		$draft = (new RemoteInteractionEventFactory())->forLocalPost(
			$post,
			$actor->actorId,
			$kind,
			$removed,
			$emoji,
			$recipients,
			Time::format($occurredAt),
		);
		if ($draft !== null) {
			$broker->publish($draft);
		}
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	/**
	 * Whether the post author personally hid the domain the reacting actor
	 * lives on. A local account id has no host and can never match.
	 */
	private function domainHiddenFor(string $recipientId, string $actorId): bool
	{
		$hidden = $this->hiddenDomains?->domainsFor($recipientId) ?? [];
		if ($hidden === []) {
			return false;
		}

		$domain = StoredModerationPolicy::domainOf($actorId);

		return $domain !== null && in_array($domain, $hidden, true);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function storeInbound(
		RemoteActor $actor,
		array $activity,
		ReactionKind $kind,
		?string $emoji,
		?string $iconUrl,
	): void {
		$object = ActivityStreams::reference($activity['object'] ?? null);
		if ($object === null) {
			throw new InboxRejectedException('invalid_activity', 'A reaction needs an object id.');
		}

		$post = $this->localPostFor(trim($object));
		if ($post === null) {
			throw new InboxRejectedException('unknown_object', 'The reaction targets an unknown local post.');
		}

		$this->authorize($post, $actor);

		$activityId = $activity['id'] ?? null;
		if (!is_string($activityId) || trim($activityId) === '') {
			throw new InboxRejectedException('invalid_activity', 'A reaction needs an activity id.');
		}

		$reaction = new Reaction(
			direction: ReactionDirection::In,
			subjectId: $actor->actorId,
			objectId: $this->activities->noteId($post),
			localPostId: $post->id,
			kind: $kind,
			emoji: $emoji,
			iconUrl: $iconUrl,
			activityId: trim($activityId),
			createdAt: $this->now(),
		);

		$inserted = true;
		$this->write(function () use ($reaction, $post, $actor, $kind, $emoji, &$inserted): void {
			try {
				$this->reactions->insert($reaction);
			} catch (DatabaseException $exception) {
				// A retransmission with a new activity id is the same identity.
				// Only a storage failure without a matching row is a real error.
				// The notification below is idempotent on its deterministic id,
				// so letting it run again heals one lost to an earlier partial
				// failure instead of skipping it forever.
				if ($this->reactions->find(
					ReactionDirection::In,
					$actor->actorId,
					$reaction->objectId,
					$kind,
					$emoji,
				) === null) {
					throw $exception;
				}

				$inserted = false;
			}

			if ($inserted) {
				$this->publishLocalInteraction(
					$post,
					$actor,
					$kind === ReactionKind::Like
						? RemoteInteractionEventFactory::KIND_LIKE
						: RemoteInteractionEventFactory::KIND_EMOJI,
					false,
					$emoji,
					$reaction->createdAt,
				);
			}
		});

		if ($post->authorId === $actor->actorId) {
			return;
		}

		if (in_array(
			$actor->actorId,
			$this->mutes?->notificationActorIds($post->authorId, $this->clock->now()) ?? [],
			true,
		) || $this->domainHiddenFor($post->authorId, $actor->actorId)) {
			// A muted actor's or hidden domain's reaction still counts; only
			// its notification is suppressed, which is what those rules mean.
			return;
		}

		$this->notifications?->recordReaction($post->authorId, $actor->actorId, $post->id, $emoji);
	}

	/**
	 * @param array<string, mixed>|string $object
	 */
	private function undo(RemoteActor $actor, array|string $object, ReactionKind $kind): void
	{
		$stored = null;
		$namedLifecycle = false;
		$target = null;

		if (is_array($object)) {
			$expected = $kind === ReactionKind::Like ? 'Like' : 'EmojiReact';
			$embeddedType = ActivityStreams::typeName($object['type'] ?? null);
			// Misskey wraps emoji reactions in Like activities, so the Undo of
			// one still says "Like" while the stored row is an Emoji reaction.
			$misskey = $kind === ReactionKind::Emoji ? RemoteEmoji::misskeyReaction($object) : null;
			if ($embeddedType !== $expected
				&& !($misskey !== null && $embeddedType === 'Like')
			) {
				throw new InboxRejectedException('invalid_activity', 'The Undo does not embed a ' . $expected . '.');
			}

			$embeddedActor = ActivityStreams::reference($object['actor'] ?? null);
			if ($embeddedActor === null || $embeddedActor !== $actor->actorId) {
				throw new InboxRejectedException('actor_mismatch', 'An actor may only undo its own reaction.');
			}

			$target = ActivityStreams::reference($object['object'] ?? null);
			if ($target === null) {
				throw new InboxRejectedException('invalid_activity', 'The embedded reaction needs an object id.');
			}

			$id = $object['id'] ?? null;
			if (is_string($id) && trim($id) !== '') {
				$namedLifecycle = true;
				$stored = $this->reactions->findByActivityId(trim($id));

				if ($stored === null) {
					// The named lifecycle is already gone — undone earlier or
					// never arrived. Falling back to the actor/object/kind
					// pair here would delete a *newer* reaction the peer did
					// not name, so a stale Undo is a satisfied no-op.
					return;
				}
			}

			if (!$namedLifecycle) {
				$content = $object['content'] ?? null;
				$emoji = $kind === ReactionKind::Emoji
					? (is_string($content) && trim($content) !== ''
						? trim($content)
						: $misskey['emoji'] ?? null)
					: null;
				$stored = $this->reactions->find(
					ReactionDirection::In,
					$actor->actorId,
					trim($target),
					$kind,
					$emoji,
				);
			}
		} elseif (trim($object) !== '') {
			$stored = $this->reactions->findByActivityId(trim($object));

			if ($stored === null) {
				// Some peers send the note URL. Removing by identity is safe
				// and makes the already-satisfied Undo a no-op.
				$post = $this->localPostFor(trim($object));
				if ($post !== null) {
					$this->write(function () use ($post, $actor, $kind): void {
						$removed = $this->reactions->remove(
							ReactionDirection::In,
							$actor->actorId,
							$this->activities->noteId($post),
							$kind,
							null,
						);

						if ($removed) {
							$this->publishLocalInteraction(
								$post,
								$actor,
								$kind === ReactionKind::Like
									? RemoteInteractionEventFactory::KIND_LIKE
									: RemoteInteractionEventFactory::KIND_EMOJI,
								true,
								null,
								$this->now(),
							);
						}
					});
				}

				return;
			}
		} else {
			throw new InboxRejectedException('invalid_activity', 'An Undo needs an object.');
		}

		if ($stored === null) {
			// The reaction never arrived or was already undone; the peer's
			// intent is satisfied.
			return;
		}

		if ($stored->direction !== ReactionDirection::In || $stored->subjectId !== $actor->actorId) {
			throw new InboxRejectedException('actor_mismatch', 'An actor may only undo its own reaction.');
		}

		if ($stored->kind !== $kind) {
			throw new InboxRejectedException(
				'invalid_activity',
				'The Undo type does not match the stored reaction.',
			);
		}

		if ($namedLifecycle && $target !== null && $stored->objectId !== trim($target)) {
			// The activity id resolved to a reaction on a different object:
			// the embedded payload is inconsistent, so nothing is removed.
			throw new InboxRejectedException(
				'invalid_activity',
				'The Undo names a reaction on a different object.',
			);
		}

		$this->write(function () use ($stored, $actor): void {
			$removed = $this->reactions->remove(
				ReactionDirection::In,
				$stored->subjectId,
				$stored->objectId,
				$stored->kind,
				$stored->emoji,
			);

			if ($removed) {
				$this->publishLocalInteractionRemoval($stored, $actor);
			}
		});
	}

	private function authorize(Post $post, RemoteActor $actor): void
	{
		if ($this->blocks->findByActor($post->authorId, $actor->actorId) !== null) {
			throw new InboxRejectedException('blocked_actor', 'The author blocks this actor.');
		}
		if ($this->inboundBlocks?->isBlocked($post->authorId, $actor->actorId) === true) {
			throw new InboxRejectedException('blocked_actor', 'This actor blocks the author.');
		}

		$allowed = match ($post->visibility) {
			Visibility::Public, Visibility::Unlisted => true,
			// A pending request is not an entitlement. The repository keeps
			// pending rows for the approval flow, so authorization must check
			// the state explicitly instead of treating any row as a follower.
			Visibility::Followers => $this->followers->findByActor(
				$post->authorId,
				$actor->actorId,
			)?->state === FollowState::Accepted,
			// A direct post is addressed to named accounts; a reaction would
			// create a public count for a private conversation.
			Visibility::Direct => false,
		};

		if (!$allowed) {
			throw new InboxRejectedException('not_authorized', 'The actor may not see this post.');
		}
	}

	private function localPostFor(string $objectId): ?Post
	{
		$prefix = $this->activities->baseUrl() . '/api/v1/posts/';
		if (!str_starts_with($objectId, $prefix)) {
			return null;
		}

		$encoded = substr($objectId, strlen($prefix));
		if ($encoded === '' || str_contains($encoded, '/')) {
			return null;
		}

		$post = $this->posts->find(rawurldecode($encoded));

		return $post === null || $post->isDeleted() ? null : $post;
	}

	/**
	 * @param list<string> $postIds
	 *
	 * @return array<string, array{likes: int, emojis: array<string, int>}>
	 */
	private function inboundCounts(array $postIds): array
	{
		return $this->reactions->countsForPosts($postIds);
	}

	/**
	 * Whether the viewer asked engagement counts to be hidden. Anonymous
	 * readers and instances without the preference service keep real counts.
	 */
	private function countsHidden(?string $userId): bool
	{
		return $userId !== null
			&& $this->userPreferences !== null
			&& $this->userPreferences->preference($userId)->hideCounts === true;
	}

	private function insertOutbound(Reaction $reaction): void
	{
		$this->reactions->insert($reaction);
	}

	/**
	 * The inbox a remote interaction is delivered to.
	 *
	 * Fresh wins: the inbox is resolved live first — the host's inbox
	 * resolver, then the full actor document — because a peer may have
	 * moved its inbox since the follow edge was stored. The reply path
	 * resolves the same way (PostService::remoteParentInbox()), so a Like
	 * and a reply to the same post agree on the target.
	 *
	 * A stored follow edge is only the fallback when no live source
	 * answers: the host's inbox resolver signs its actor request for
	 * peers that require authorized fetch and does not demand a signing
	 * key, and the full actor document also covers hosts without an
	 * inbox resolver. A failed live fetch (including a transient peer
	 * outage, which the HTTP fetcher reports as an unknown actor) falls
	 * back to the stored edge instead of refusing a delivery the stored
	 * address can still carry. Only when no source at all names an
	 * inbox does the write refuse, as before.
	 *
	 * @throws ReactionException when no usable inbox can be resolved
	 */
	private function remoteInbox(string $userId, string $actorId): string
	{
		$inbox = $this->actorInboxes?->inboxFor($actorId);
		if (is_string($inbox) && trim($inbox) !== '') {
			return trim($inbox);
		}

		if ($this->remoteActors !== null) {
			try {
				$actor = $this->remoteActors->fetch($actorId);
			} catch (UnknownActorException) {
				$actor = null;
			}

			if ($actor !== null && $actor->actorId === $actorId && trim($actor->inboxUrl) !== '') {
				return $actor->inboxUrl;
			}
		}

		$followed = $this->following->find($userId, $actorId);
		$inbox = $followed?->inboxUrl;
		if (is_string($inbox) && trim($inbox) !== '') {
			return trim($inbox);
		}

		throw new ReactionException(
			'remote_delivery_unreachable',
			'The remote author inbox cannot be resolved on this instance.',
		);
	}

	/**
	 * @param array<string, mixed> $activity
	 * @param array<string, mixed>|null $guard freshness descriptor re-checked at dispatch
	 */
	private function pushDelivery(
		string $userId,
		string $actorId,
		string $objectId,
		string $inbox,
		array $activity,
		?array $guard = null,
	): void {
		$payload = [
			'inbox' => $inbox,
			'activity' => $activity,
			'key_id' => $this->activities->keyId($userId),
			// The dispatch-time policy re-check: a block created after this
			// enqueue must still stop the send.
			'policy' => [
				'subject_id' => $userId,
				'actor_id' => $actorId,
			],
		];
		if ($guard !== null) {
			$payload['guard'] = $guard;
		}

		$job = $this->queue->push(
			JobType::FEDERATION_DELIVER,
			$payload,
			subject: JobSubject::account($userId),
		);

		$this->recordDelivery($userId, $actorId, $objectId, $inbox, $activity, $job->id);
	}

	/**
	 * Remembers where this interaction delivery got to. The queue deletes a
	 * completed job, so without the record "delivered" and "never queued"
	 * look the same — and a dead-lettered delivery would be invisible to
	 * its owner. Recording is best-effort like the enqueue itself: an
	 * activity without a string id or an inbox without a parseable host
	 * still gets its job, just no diagnostic row.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function recordDelivery(
		string $userId,
		string $actorId,
		string $objectId,
		string $inbox,
		array $activity,
		string $jobId,
	): void {
		if ($this->interactionDeliveries === null) {
			return;
		}

		$activityId = $activity['id'] ?? null;
		$activityType = $activity['type'] ?? null;
		$host = parse_url($inbox, PHP_URL_HOST);
		if (!is_string($activityId) || $activityId === ''
			|| !is_string($activityType) || $activityType === ''
			|| !is_string($host) || trim($host) === ''
		) {
			return;
		}

		$now = $this->now();
		$this->interactionDeliveries->record(new InteractionDelivery(
			jobId: $jobId,
			subjectId: $userId,
			actorId: $actorId,
			objectId: $objectId,
			activityId: $activityId,
			activityType: $activityType,
			inbox: $inbox,
			host: $host,
			state: InteractionDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $now,
			updatedAt: $now,
		));
	}

	/**
	 * The freshness descriptor a delivery job carries so the worker can skip
	 * it when the interaction it announces has been superseded.
	 *
	 * @return array<string, mixed>
	 */
	private function interactionGuard(
		string $userId,
		string $objectId,
		string $kind,
		?string $emoji,
		string $activityId,
		string $operation,
	): array {
		return [
			'type' => 'reaction',
			'subject_id' => $userId,
			'object_id' => $objectId,
			'kind' => $kind,
			'emoji' => $emoji,
			'activity_id' => $activityId,
			'operation' => $operation,
		];
	}

	/**
	 * Runs the reaction row and its delivery enqueue in one transaction when
	 * the host supplied a runner. Without it a queue failure after the row
	 * commits would strand the interaction: the retry sees the stored row
	 * and never enqueues the delivery again.
	 */
	private function write(callable $work): void
	{
		if ($this->transactions === null) {
			$work();
			return;
		}

		$this->transactions->transaction($work);
	}

	private function mayDeliverRemoteInteraction(string $userId, string $actorId): bool
	{
		// A suspended actor (or a blocked domain) receives nothing; a silenced
		// one still does — the silence only hides it from local audiences.
		return $this->blocks->findByActor($userId, $actorId) === null
			&& $this->inboundBlocks?->isBlocked($userId, $actorId) !== true
			&& $this->moderation?->allowsFederation($actorId) !== false;
	}

	private function now(): DateTimeImmutable
	{
		return Time::toSecondPrecision($this->clock->now());
	}
}
