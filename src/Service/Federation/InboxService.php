<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\ActorResolver;
use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowPolicy;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Post\QuoteState;
use AlohaSocial\Core\Service\QuoteService;
use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdateStore;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\UnknownActorException;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityStreams;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\SignatureException;
use AlohaSocial\Core\Service\AccountMoveException;
use AlohaSocial\Core\Service\AccountMoveService;
use AlohaSocial\Core\Service\FollowActor;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\Moderation\ModerationService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\ReplyPolicyService;
use AlohaSocial\Core\Support\Time;
use Throwable;

use function array_fill_keys;
use function array_filter;
use function array_is_list;
use function array_unique;
use function array_values;
use function hash;
use function in_array;
use function is_string;

/**
 * Accepts one signed ActivityPub activity from a remote server.
 *
 * The order is deliberate:
 *
 * 1. the request must be signed;
 * 2. the key id must resolve to an actor;
 * 3. the signature must verify over the raw body and the signed headers;
 * 4. the activity actor must be the actor that owns the key;
 * 5. the host's optional policy must allow the actor;
 * 6. the activity id must not have been accepted before;
 * 7. content types require a local follower; only then does anything change.
 *
 * A Follow creates the follower edge and queues an Accept for the follower's
 * inbox. An Accept/Reject updates an outgoing pending follow only when the
 * signing actor is its target and the embedded Follow id matches. An
 * Undo(Follow) removes the edge. Create, Delete and Announce are accepted
 * only from an actor followed by at least one local account; they change the
 * remote-post store, which the home timeline reads.
 *
 * Like, EmojiReact and their Undo are deliberately not gated on a follow
 * edge: a public post may be liked by any actor that can see it. The reaction
 * service applies the post's audience and the author's block list instead, and
 * keys the row by actor/object/kind/emoji so a retransmission with a new
 * activity id cannot be counted twice.
 *
 * Every refusal is an {@see InboxRejectedException} with a stable reason; this
 * class knows nothing about HTTP status codes.
 */
final class InboxService
{
	/** The clock window a signed request may be off by. */
	public const MAX_SKEW_SECONDS = 300;

	public function __construct(
		private readonly ActorResolver $actors,
		private readonly FollowerService $followers,
		private readonly FollowingService $following,
		private readonly RemotePostRepository $remotePosts,
		private readonly ActivityLog $replay,
		private readonly ActivityFactory $activities,
		private readonly RemotePostFactory $remotePostFactory,
		private readonly JobQueue $queue,
		private readonly Clock $clock,
		private readonly ?BlockedActorPolicy $blockedActors = null,
		private readonly ?FollowPolicy $followPolicy = null,
		private readonly ?LocalActorProfileProvider $profiles = null,
		private readonly ?RemoteMediaService $remoteMedia = null,
		private readonly ?NotificationService $notifications = null,
		private readonly ?PendingRemoteUpdateStore $pendingUpdates = null,
		private readonly ?ReactionService $reactions = null,
		private readonly ?RemotePollService $remotePolls = null,
		private readonly ?QuoteService $quotes = null,
		private readonly ?ModerationService $moderation = null,
		private readonly ?ModerationPolicy $moderationPolicy = null,
		private readonly ?AccountMoveService $accountMoves = null,
		private readonly ?\AlohaSocial\Core\Service\Story\StoryService $storyService = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
		private readonly ?\AlohaSocial\Core\Domain\Federation\LocalActorDirectory $localActors = null,
		private readonly ?EventBroker $eventBroker = null,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?PostRepository $posts = null,
		private readonly ?BlockRepository $blocks = null,
		private readonly ?MuteRepository $mutes = null,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		private readonly ?RemotePostImporter $remoteImporter = null,
		private readonly ?RemoteObjectTombstoneStore $remoteTombstones = null,
		private readonly ?ReplyPolicyService $replyPolicies = null,
		private readonly ?LocalRelationshipService $localRelationships = null,
		private readonly ?BoostChainResolver $boostChains = null,
		private readonly ?\AlohaSocial\Core\Service\ReplyRequestService $replyRequests = null,
		private readonly ?string $expectedHost = null,
	) {
	}

	/**
	 * @param array<string, string> $headers lower-case header names
	 * @param array<string, mixed>  $activity the already decoded JSON object
	 *
	 * @throws InboxRejectedException  when the request must be refused
	 * @throws \AlohaSocial\Core\Exceptions\ConfigurationException when the instance URL is missing
	 */
	public function receive(string $body, array $headers, string $path, array $activity): void
	{
		$actor = $this->verifySignature($body, $headers, $path);

		$activityId = $activity['id'] ?? null;
		// JSON-LD forms are normalized once, here: `type` may be a compact
		// IRI, a full ActivityStreams IRI or a list, and `actor` may be an
		// embedded object. Anything outside the fixed vocabulary stays
		// unresolved and reaches the dispatch as an unsupported type.
		$type = ActivityStreams::activityType($activity['type'] ?? null)
			?? ActivityStreams::typeNames($activity['type'] ?? null)[0]
			?? null;
		$actorId = ActivityStreams::reference($activity['actor'] ?? null);

		if (!is_string($activityId) || trim($activityId) === '' || !is_string($type) || $actorId === null) {
			throw new InboxRejectedException(
				'invalid_activity',
				'An activity needs a string "id", "type" and "actor".',
			);
		}

		$activityId = trim($activityId);
		if (mb_strlen($activityId) > RemotePost::MAX_ID_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The activity id is too long.');
		}

		$activity['id'] = $activityId;
		$activity['type'] = $type;
		$activity['actor'] = $actorId;

		if ($actorId !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'The activity actor does not own the signing key.',
			);
		}

		if ($this->blockedActors?->isBlocked($actor->actorId) === true) {
			throw new InboxRejectedException(
				'blocked_actor',
				'This actor is blocked on this instance.',
			);
		}

		// Suspension refuses ingest; a silence only hides the actor from local
		// audiences, so its activities are still accepted and stored.
		if ($this->moderationPolicy?->allowsFederation($actor->actorId) === false) {
			throw new InboxRejectedException(
				'moderation_blocked',
				'This actor is not allowed by the instance moderation policy.',
			);
		}

		$digest = hash('sha256', $body);
		$claimed = $this->replay->claim($activityId, $this->clock->now(), $digest);
		if (!$claimed) {
			// A duplicate Accept/Reject is a retry of the same response. It
			// must not be treated as a new state transition, but it is safe
			// to re-apply because the repository only moves a pending row.
			if ($type === 'Accept' || $type === 'Reject') {
				$this->handleFollowResponse(
					$actor,
					$activity,
					$type === 'Accept' ? FollowState::Accepted : FollowState::Rejected,
				);

				return;
			}

			// Reactions are keyed by identity, not by the activity id, so a
			// retransmitted Like/EmojiReact/Undo is already applied. Refusing it
			// would make a peer retry a delivery that can never change state.
			if ($type === 'Like' || $type === 'EmojiReact' || $type === 'Undo' || $type === 'Block' || $type === 'Flag'
				|| $type === 'Move'
			) {
				return;
			}

			// An identical retry of an already-processed activity is a no-op:
			// the peer never saw our acceptance and delivers the same bytes
			// again. A different payload under a claimed id is a conflict.
			if ($this->replay->digest($activityId) === $digest) {
				return;
			}

			throw new InboxRejectedException(
				'replayed_activity',
				'This activity has already been accepted.',
			);
		}

		try {
			match ($type) {
				'Follow' => $this->handleFollow($actor, $activity),
				'Block' => $this->handleBlock($actor, $activity),
				'Like' => $this->requireReactions()->receiveLike($actor, $activity),
				'EmojiReact' => $this->requireReactions()->receiveEmojiReact($actor, $activity),
				'Accept' => $this->handleFollowOrQuoteResponse($actor, $activity, FollowState::Accepted),
				'Reject' => $this->handleFollowOrQuoteResponse($actor, $activity, FollowState::Rejected),
				'QuoteRequest' => $this->handleQuoteRequest($actor, $activity),
				'ReplyRequest' => $this->handleReplyRequest($actor, $activity),
				'Move' => $this->handleMove($actor, $activity),
				'Undo' => $this->handleUndo($actor, $activity),
				'Add' => $this->handleAdd($actor, $activity),
				'Create' => $this->handleCreate($actor, $activity),
				'Update' => $this->handleUpdate($actor, $activity),
				'Delete' => $this->handleDelete($actor, $activity),
				'Announce' => $this->handleAnnounce($actor, $activity),
				'Flag' => $this->handleFlag($actor, $activity),
				default => throw new InboxRejectedException(
					'unsupported_activity',
					'Unsupported activity type "' . $type . '".',
				),
			};
		} catch (Throwable $exception) {
			// A bad request must not burn the activity id: the peer may fix
			// its document and deliver the very same activity again. This is
			// safe after a committed persist, too: the handlers run their
			// post-persist steps (reply/reblog notification, pending early
			// Update) INSIDE the persist closure, so a failure either rolls
			// the whole step back (transactional hosts) or leaves the retry
			// to heal them idempotently on re-delivery (see handleCreate's
			// retransmission branch). Keep it that way: new steps after a
			// persist call must move into the closure, not after it.
			$this->replay->release($activityId);

			throw $exception;
		}
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function verifySignature(string $body, array $headers, string $path): RemoteActor
	{
		$signature = $headers['signature'] ?? null;
		if (!is_string($signature) || trim($signature) === '') {
			throw new InboxRejectedException('signature_required', 'The request is not signed.');
		}

		try {
			$parameters = HttpSignature::parseSignatureHeader($signature);
		} catch (SignatureException) {
			throw new InboxRejectedException('invalid_signature', 'The Signature header is malformed.');
		}

		$keyId = $parameters['keyid'] ?? null;
		if (!is_string($keyId) || trim($keyId) === '') {
			throw new InboxRejectedException('invalid_signature', 'The signature does not name a key id.');
		}

		try {
			$actor = $this->actors->resolveByKeyId($keyId);
		} catch (UnknownActorException) {
			throw new InboxRejectedException('unknown_actor', 'The signing actor could not be resolved.');
		}

		try {
			HttpSignature::verify(
				$actor->publicKeyPem,
				'POST',
				$path,
				$headers,
				$body,
				self::MAX_SKEW_SECONDS,
				$this->clock->now(),
				$this->expectedHost,
			);
		} catch (SignatureException $exception) {
			$reason = $exception->reason === 'stale_date' ? 'signature_expired' : 'invalid_signature';

			throw new InboxRejectedException($reason, 'The signature could not be verified.');
		}

		return $actor;
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	/**
	 * A signed Flag only files a report; it never changes publication state.
	 * The signer is the reporter, the object is a target URL and the content
	 * is bounded evidence. Evidence is not delivered anywhere else.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function handleFlag(RemoteActor $actor, array $activity): void
	{
		if ($this->moderation === null) {
			throw new InboxRejectedException(
				'moderation_not_configured',
				'This instance does not accept federated reports.',
			);
		}

		$content = $activity['content'] ?? null;
		$this->moderation->submitRemoteFlag(
			$actor->actorId,
			$activity['object'] ?? null,
			is_string($content) ? $content : null,
		);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleCreate(RemoteActor $actor, array $activity): void
	{
		// A vote arrives as a Create(Note) aimed at one of our polls. It is
		// checked before the follow gate: any signed actor may vote on a
		// public poll, and the vote is recorded rather than imported as a
		// reply. An ordinary reply returns false and keeps the normal path.
		$object = $activity['object'] ?? null;
		if ($this->remotePolls !== null && is_array($object)
			&& $this->remotePolls->recordInboundVote($actor, $object, Time::toSecondPrecision($this->clock->now()))
		) {
			return;
		}

		if (!$this->isFollowed($actor)) {
			$this->requireAddressedReply($actor, $activity);
		}

		$post = $this->remotePostFactory->fromCreate($actor->actorId, $activity, $actor->followersUrl);
		$this->requireReplyAllowed($post, $actor);

		// A Delete that arrived before this Create — or a backfill surfacing
		// an object the author already removed — must not resurrect it. The
		// delivery is still accepted; there is simply nothing to store.
		if ($this->isTombstoned($post->actorId, $post->objectId, $post->activityId)) {
			return;
		}

		// A Create is idempotent by object, not only by activity id: the
		// interaction cache may already hold a placeholder row for the same
		// object, and a peer may retry with a fresh activity id. A
		// cache-filled row (its activity id is the object id itself) gives
		// way to the delivered activity; an already stored post makes this
		// delivery a retransmission.
		$existing = $this->remotePosts->findPostByObjectId($post->objectId);
		$replacePlaceholder = false;
		if ($existing !== null && $existing->actorId === $post->actorId) {
			if ($existing->activityId !== $post->objectId) {
				// Retransmission of an already stored post. Heal the
				// post-persist steps that a failed first attempt may have
				// skipped (notification for a local parent, a pending
				// early Update): both are idempotent — the notification id
				// is deterministic and the pending take is one-shot — so a
				// fully successful first delivery simply no-ops here.
				$this->notifyForLocalReply($post, $actor);
				$this->applyPendingUpdate($post, $actor);

				return;
			}

			if ($post->activityId === $existing->activityId) {
				// Some software addresses the Create and its object with one
				// URI, so the delivered activity id is the placeholder's
				// primary key. Tombstoning it first would make the insert
				// conflict with its own row and reject every retry; replace
				// the row in place instead.
				$replacePlaceholder = true;
			} else {
				$this->remotePosts->softDeletePostByObjectId(
					$post->objectId,
					$post->actorId,
					Time::toSecondPrecision($this->clock->now()),
				);
			}
		}

		if ($this->remotePolls !== null && is_array($object) && $post->objectType === RemoteObjectType::Question) {
			$this->remotePolls->importQuestion(
				$post,
				$object,
				$post->activityId,
				Time::toSecondPrecision($this->clock->now()),
				$this->remotePostFactory->sourceRevision($activity),
			);
		}

		// Reply interaction, the parent author's notification and a pending
		// early Update commit or roll back WITH the post: outside this
		// closure a failure after the insert would strand all three beyond
		// the reach of a retry (the stored row short-circuits delivery).
		$this->persistRemotePostAndStreamEvent(
			$post,
			$activity,
			$replacePlaceholder,
			$actor->followersUrl,
			function () use ($post, $actor): void {
				$this->publishReplyInteraction($post, $actor);
				$this->notifyForLocalReply($post, $actor);

				// An Update that arrived before this Create is applied now, so the
				// first version the timeline shows is the one the author last wrote.
				$this->applyPendingUpdate($post, $actor);
			},
		);
	}

	/**
	 * Applies an author's edit to a stored post, or holds it until the post
	 * arrives.
	 *
	 * Ownership is the stored row's actor, not just the signer: an Update may
	 * only change the object its own author wrote. A version that is not newer
	 * than the applied one is ignored, so retries and out-of-order deliveries
	 * converge on the newest version instead of flapping between them.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function handleUpdate(RemoteActor $actor, array $activity): void
	{
		$targetId = $this->remotePostFactory->targetId($activity['object'] ?? null, 'Update');
		$target = $this->remotePosts->findPostByObjectId($targetId);
		$this->requireStoredContentAccess($actor, $target);

		if ($target === null) {
			// An edit for a tombstoned object must not wait around for a
			// Create that will never be stored.
			if ($this->remoteTombstones?->isDeleted(
				$actor->actorId,
				$targetId,
				Time::toSecondPrecision($this->clock->now()),
			) === true) {
				return;
			}

			// The Create may still be in flight. Holding the edit is what
			// keeps an out-of-order pair from publishing superseded text. The
			// factory validates ownership and content before anything is held.
			$this->pendingUpdates?->store($this->remotePostFactory->pendingUpdate(
				$actor->actorId,
				$activity,
				Time::toSecondPrecision($this->clock->now()),
				$actor->followersUrl,
			));

			return;
		}

		if ($target->actorId !== $actor->actorId) {
			throw new InboxRejectedException('actor_mismatch', 'An actor may only update its own post.');
		}

		$updated = $this->remotePostFactory->fromUpdate($target, $activity, $actor->followersUrl);

		if ($target->updatedAt !== null && $updated->updatedAt !== null && $updated->updatedAt <= $target->updatedAt) {
			// A replay or an older version delivered late: the applied version
			// stays, and the peer's next newer edit will still apply.
			return;
		}

		$this->persistRemotePostUpdateAndStreamEvent($updated, $activity, $actor->actorId, $actor->followersUrl);
	}

	/** @param array<string, mixed> $activity */
	private function persistRemotePostUpdateAndStreamEvent(RemotePost $post, array $activity, string $actorId, ?string $followersUrl = null): void
	{
		$persist = function () use ($post, $activity, $actorId, $followersUrl): void {
			$updatedAt = $post->updatedAt ?? Time::toSecondPrecision($this->clock->now());
			$this->remotePosts->updatePostContent(
				$post->objectId,
				$actorId,
				$post->content,
				$post->contentWarning,
				$updatedAt,
				$post->audience,
				$post->objectType,
				$post->metadata,
				$post->replyPolicy,
				$post->hashtags,
			);

			$object = $activity['object'] ?? null;
			if ($this->remotePolls !== null && is_array($object) && $post->objectType->value === 'question') {
				$this->remotePolls->importQuestion(
					$post,
					$object,
					$post->activityId,
					Time::toSecondPrecision($this->clock->now()),
					$updatedAt,
				);
			}

			// An edit can add, change or remove attachments: links are
			// reconciled with the revision inside this transaction, then the
			// queued import fetches newly advertised media. The stored
			// advertised set filters stale jobs, so a queued import from an
			// older revision cannot resurrect a removed attachment.
			$this->remoteMedia?->reconcile($post, $object);
			$this->remoteMedia?->schedule($post, $object);

			if ($this->eventBroker === null) {
				return;
			}
			$draft = (new RemoteStatusEventFactory())->forUpdate(
				$post,
				$activity,
				$this->streamRecipientIds($post),
				$followersUrl,
			);
			if ($draft !== null) {
				$this->eventBroker->publish($draft);
			}
		};

		if ($this->transactions === null) {
			$persist();
			return;
		}

		$this->transactions->transaction($persist);
	}

	private function applyPendingUpdate(RemotePost $post, RemoteActor $actor): void
	{
		$pending = $this->pendingUpdates?->take(
			$post->objectId,
			$actor->actorId,
			Time::toSecondPrecision($this->clock->now()),
		);

		if ($pending === null) {
			return;
		}

		if ($pending->revision !== null) {
			// The held object carries the full revision — type, title, event
			// and media — so it merges over the created post exactly like a
			// late Update would. A widening audience claim is still dropped
			// while the rest of the edit applies.
			try {
				$updated = $this->remotePostFactory->applyRevision(
					$post,
					$pending->revision,
					$pending->updatedAt,
					$pending->audience,
				);
			} catch (InboxRejectedException $exception) {
				if ($exception->reason !== 'unsupported_audience' || $pending->audience === null) {
					throw $exception;
				}

				$updated = $this->remotePostFactory->applyRevision(
					$post,
					$pending->revision,
					$pending->updatedAt,
					null,
				);
			}

			$apply = function () use ($post, $actor, $updated, $pending): void {
				$this->remotePosts->updatePostContent(
					$post->objectId,
					$actor->actorId,
					$updated->content,
					$updated->contentWarning,
					$updated->updatedAt ?? $pending->updatedAt,
					$updated->audience,
					$updated->objectType,
					$updated->metadata,
					$updated->replyPolicy,
					$updated->hashtags,
				);

				// The held revision reconciles its attachments exactly like a
				// live Update, then queues the fetch for newly advertised
				// media inside the same transaction.
				$this->remoteMedia?->reconcile($updated, $pending->revision);
				$this->remoteMedia?->schedule($updated, $pending->revision);
			};

			if ($this->transactions === null) {
				$apply();
			} else {
				$this->transactions->transaction($apply);
			}

			return;
		}

		// The held edit's audience claim is checked against the audience the
		// Create established: a widening claim is dropped while the content
		// edit still applies, matching what a late Update would do.
		$audience = null;
		if ($pending->audience !== null) {
			try {
				$audience = $this->remotePostFactory->resolveUpdateAudience(
					$post->audience,
					$pending->audience,
				);
			} catch (InboxRejectedException) {
				$audience = $post->audience;
			}
		}

		$this->remotePosts->updatePostContent(
			$post->objectId,
			$actor->actorId,
			$pending->content,
			$pending->contentWarning,
			$pending->updatedAt,
			$audience,
			$post->objectType,
			$post->metadata,
			$post->replyPolicy,
			$this->remotePostFactory->revisionHashtags($post, $pending->content),
		);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleAnnounce(RemoteActor $actor, array $activity): void
	{
		$objectId = $this->remotePostFactory->targetId($activity['object'] ?? null, 'Announce');
		$canonicalId = $this->boostChains?->resolve($objectId) ?? $objectId;
		if ($canonicalId !== $objectId) {
			// A boost of a boost names the earlier Announce's activity id.
			// Retarget the announced reference to the canonical object so
			// the stored row counts toward the root post, not the chain hop.
			$activity['object'] = $canonicalId;
			$objectId = $canonicalId;
		}
		if (!$this->isFollowed($actor)) {
			$this->requireAddressedBoost($actor, $objectId);
		}

		$target = $this->remotePosts->findPostByObjectId($objectId);
		if ($target === null && $this->activities->postIdFromUrl($objectId) === null) {
			// A boost of a remote object the store does not know yet still
			// reconciles against the canonical fetch: the snapshot never
			// prefers the announcer's embedded copy over the origin's. A
			// local post id can never be an import target.
			$target = $this->importRemoteTarget($objectId);
		}

		$post = $this->remotePostFactory->fromAnnounce($actor->actorId, $activity, $target, $actor->followersUrl);

		// A boost must not smuggle back an object its author already deleted:
		// the embedded author is verified content, so an owner-scoped
		// tombstone still applies even though the announcer is somebody else.
		$author = $post->objectAuthorId;
		if ($author !== null && $this->remoteTombstones?->isDeleted(
			$author,
			$post->objectId,
			Time::toSecondPrecision($this->clock->now()),
		) === true) {
			return;
		}

		// A stored boost under this activity id means a previous attempt
		// persisted and then failed after (or the peer retries a delivered
		// boost): heal the target author's notification — idempotent by
		// deterministic notification id — instead of re-inserting into the
		// primary key and looping on replayed_activity.
		$storedBoost = $this->remotePosts->findByActivityId($post->activityId);
		if ($storedBoost !== null && $storedBoost->deletedAt === null) {
			$this->notifyForLocalReblog($objectId, $actor);

			return;
		}

		$persist = function () use ($post, $activity, $actor, $objectId): void {
			$this->insertRemotePost($post);

			// The media import job commits with the boost row, like the
			// Create and Update paths.
			$this->remoteMedia?->schedule($post, $activity['object'] ?? null);

			if ($this->eventBroker !== null) {
				$draft = (new RemoteStatusEventFactory())->forAnnounce(
					$post,
					$this->streamRecipientIds($post),
				);
				if ($draft !== null) {
					$this->eventBroker->publish($draft);
				}

				// The boost is also engagement on its target's counts; the
				// target's own audience decides who may hear about it.
				$this->publishBoostInteraction(
					$post->objectId,
					$actor,
					false,
					Time::format($post->publishedAt),
				);
			}

			// The target author's reblog notification commits or rolls back
			// with the boost row, for the same reason as in handleCreate().
			$this->notifyForLocalReblog($objectId, $actor);
		};

		if ($this->transactions === null) {
			$persist();
		} else {
			$this->transactions->transaction($persist);
		}
	}

	private function notifyForLocalReply(RemotePost $reply, RemoteActor $actor): void
	{
		if ($this->posts === null || $this->notifications === null || $reply->inReplyToId === null) {
			return;
		}

		$postId = $this->activities->postIdFromUrl($reply->inReplyToId);
		$parent = $postId === null ? null : $this->posts->find($postId);
		if ($parent === null || !$this->localPostVisibleTo($parent, $actor)
			|| !$this->shouldNotify($parent->authorId, $actor->actorId)
		) {
			return;
		}

		$this->notifications->recordMention($parent->authorId, $actor->actorId, $reply->objectId);
	}

	private function notifyForLocalReblog(string $objectId, RemoteActor $actor): void
	{
		if ($this->posts === null || $this->notifications === null) {
			return;
		}

		$postId = $this->activities->postIdFromUrl($objectId);
		$post = $postId === null ? null : $this->posts->find($postId);
		if ($post === null || !$this->localPostVisibleTo($post, $actor)
			|| !$this->shouldNotify($post->authorId, $actor->actorId)
		) {
			return;
		}

		$this->notifications->recordReblog($post->authorId, $actor->actorId, $post->id);
	}

	/**
	 * The parent-side interaction event for a remote reply.
	 *
	 * A reply produces its own `status.created` for the replier's followers;
	 * this draft tells the parent's audience that its counts changed. Only a
	 * reply whose own audience was verified non-direct may broadcast that —
	 * an unaddressed or direct reply fails closed like every other event.
	 */
	private function publishReplyInteraction(RemotePost $reply, RemoteActor $actor): void
	{
		if ($reply->inReplyToId === null
			|| $reply->audience === null
			|| $reply->audience === Visibility::Direct
		) {
			return;
		}

		$this->publishParentInteraction(
			$reply->inReplyToId,
			$actor,
			RemoteInteractionEventFactory::KIND_REPLY,
			false,
			Time::format($reply->publishedAt),
		);
	}

	/**
	 * The parent-side interaction event for a remote Announce, added or
	 * undone. The announced object may be one of our posts or a stored
	 * remote post; anything else has no audience here to notify.
	 */
	private function publishBoostInteraction(string $objectId, RemoteActor $actor, bool $removed, string $occurredAt): void
	{
		$this->publishParentInteraction(
			$objectId,
			$actor,
			RemoteInteractionEventFactory::KIND_BOOST,
			$removed,
			$occurredAt,
		);
	}

	/**
	 * Resolves the interacted object — local post first, stored remote post
	 * second — and publishes the matching interaction draft. The status
	 * owner's audience decides both the stream audience and the recipients;
	 * recipients who hid the acting domain are filtered out so the payload
	 * never names an actor its reader chose not to see.
	 */
	private function publishParentInteraction(
		string $objectRef,
		RemoteActor $actor,
		string $kind,
		bool $removed,
		string $occurredAt,
	): void
	{
		$broker = $this->eventBroker;
		if ($broker === null) {
			return;
		}

		$factory = new RemoteInteractionEventFactory();
		$draft = null;

		$postId = $this->activities->postIdFromUrl($objectRef);
		$parent = $postId === null || $this->posts === null
			? null
			: $this->posts->find($postId);
		if ($parent !== null && !$parent->isDeleted()) {
			$draft = $factory->forLocalPost(
				$parent,
				$actor->actorId,
				$kind,
				$removed,
				null,
				$this->localPostInteractionRecipients($parent, $actor),
				$occurredAt,
			);
		} else {
			$remoteParent = $this->remotePosts->findPostByObjectId($objectRef);
			if ($remoteParent !== null) {
				$draft = $factory->forRemotePost(
					$remoteParent,
					$actor->actorId,
					$kind,
					$removed,
					null,
					$this->remoteInteractionRecipients($remoteParent->actorId, $actor),
					$occurredAt,
				);
			}
		}

		if ($draft !== null) {
			$broker->publish($draft);
		}
	}

	/**
	 * The audience a local post's own lifecycle events use — its author plus
	 * the local accounts following them — minus hidden-domain readers.
	 *
	 * @return list<string>
	 */
	private function localPostInteractionRecipients(Post $parent, RemoteActor $actor): array
	{
		$recipients = [$parent->authorId];
		foreach ($this->localRelationships?->localFollowerIds($parent->authorId) ?? [] as $followerId) {
			$recipients[] = $followerId;
		}

		return $this->filterInteractionRecipients($recipients, $actor->actorId);
	}

	/**
	 * The local accounts following a remote status owner, minus
	 * hidden-domain readers.
	 *
	 * @return list<string>
	 */
	private function remoteInteractionRecipients(string $ownerActorId, RemoteActor $actor): array
	{
		return $this->filterInteractionRecipients(
			$this->following->localUserIdsForActor($ownerActorId),
			$actor->actorId,
		);
	}

	/**
	 * @param list<string> $recipients
	 *
	 * @return list<string>
	 */
	private function filterInteractionRecipients(array $recipients, string $actorId): array
	{
		return array_values(array_unique(array_filter(
			$recipients,
			fn (string $userId): bool => !$this->domainHiddenFor($userId, $actorId),
		)));
	}

	private function shouldNotify(string $recipientId, string $actorId): bool
	{
		if ($this->blocks?->findByActor($recipientId, $actorId) !== null) {
			return false;
		}

		if ($this->domainHiddenFor($recipientId, $actorId)) {
			return false;
		}

		return !in_array(
			$actorId,
			$this->mutes?->notificationActorIds($recipientId, $this->clock->now()) ?? [],
			true,
		);
	}

	/**
	 * Local followers eligible for a remote status stream event. Recipients
	 * who personally hid the author's domain are removed here so the host
	 * broker never has to know about per-reader hides; when nobody remains
	 * the event factory simply produces no draft.
	 *
	 * @return list<string>
	 */
	private function streamRecipientIds(RemotePost $post): array
	{
		$recipients = $this->following->localUserIdsForActor($post->actorId);
		$hiddenDomains = $this->hiddenDomains;
		if ($hiddenDomains === null || $recipients === []) {
			return $recipients;
		}

		$domain = StoredModerationPolicy::domainOf($post->actorId);
		if ($domain === null) {
			return $recipients;
		}

		$hiders = array_fill_keys($hiddenDomains->userIdsForDomain($domain), true);

		return array_values(array_filter(
			$recipients,
			static fn (string $userId): bool => !isset($hiders[$userId]),
		));
	}

	/**
	 * Whether the recipient personally hid the domain the actor lives on.
	 * A local account id has no host and can never match.
	 */
	private function domainHiddenFor(string $recipientId, string $actorId): bool
	{
		return DomainHides::actorIsHidden(
			$this->hiddenDomains?->domainsFor($recipientId) ?? [],
			$actorId,
		);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleAdd(RemoteActor $actor, array $activity): void
	{
		if ($this->storyService === null) {
			throw new InboxRejectedException('stories_not_configured', 'This instance does not accept stories.');
		}

		$this->storyService->receiveAdd($actor->actorId, $activity);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleDelete(RemoteActor $actor, array $activity): void
	{
		$targetId = $this->remotePostFactory->targetId($activity['object'] ?? null, 'Delete');

		if ($this->storyService?->hasObject($targetId) === true) {
			$this->requireFollowedContent($actor);
			$this->storyService->receiveDelete($actor->actorId, $targetId);

			return;
		}

		// A peer can delete either a Create/Announce by activity id or the
		// Note itself. The actor must own whichever row matches; an unfollowed
		// actor may only touch rows it owns, everything else keeps the gate.
		$byActivity = $this->remotePosts->findByActivityId($targetId);
		if ($byActivity !== null) {
			$this->requireStoredContentAccess($actor, $byActivity);
			if ($byActivity->actorId !== $actor->actorId) {
				throw new InboxRejectedException(
					'actor_mismatch',
					'An actor may only delete its own activity.',
				);
			}

			$this->deleteStoredRemotePost($actor, $activity, $byActivity, $targetId);

			return;
		}

		$post = $this->remotePosts->findPostByObjectId($targetId);
		if ($post === null) {
			$this->requireFollowedContent($actor);
			// A Delete for something not stored is already satisfied; peers
			// retry deliveries, and treating that as an error would loop.
			// The tombstone is what stops a delayed Create or backfill from
			// resurrecting the object later.
			$this->recordTombstones($actor, $activity, [$targetId]);

			return;
		}

		$this->requireStoredContentAccess($actor, $post);
		if ($post->actorId !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'An actor may only delete its own post.',
			);
		}

		$this->deleteStoredRemotePost($actor, $activity, $post, $targetId);
	}

	/**
	 * Soft-deletes one stored remote row — and, for a post, every live boost
	 * snapshot of it — then publishes the matching stream deletes in the same
	 * transaction so a client never sees the row gone without its event.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function deleteStoredRemotePost(RemoteActor $actor, array $activity, RemotePost $stored, string $targetId): void
	{
		$deletedAt = Time::toSecondPrecision($this->clock->now());
		$work = function () use ($actor, $activity, $stored, $targetId, $deletedAt): void {
			// Boosts are read before the cascade delete: the repository only
			// returns live rows, and each one needs its own status.deleted so
			// streams can retract the create event its Announce published.
			$boosts = $this->eventBroker !== null && $stored->kind === RemotePostKind::Post
				? $this->remotePosts->boostsForObject($stored->objectId)
				: [];

			$this->remotePosts->softDeleteByActivityId(
				$stored->activityId,
				$stored->actorId,
				$deletedAt,
			);

			// Deleting the post's Create also retires every boost wrapper
			// showing its snapshot. A deleted Announce is only its own row.
			if ($stored->kind === RemotePostKind::Post) {
				$this->remotePosts->softDeleteBoostsByObjectId($stored->objectId, $deletedAt);
			}

			$broker = $this->eventBroker;
			if ($broker !== null) {
				$factory = new RemoteStatusEventFactory();
				$occurredAt = Time::format($deletedAt);
				$this->publishDeleteDraft($broker, $factory, $stored, $occurredAt);
				foreach ($boosts as $boost) {
					$this->publishDeleteDraft($broker, $factory, $boost, $occurredAt);
				}
			}

			$this->recordTombstones($actor, $activity, [$targetId, $stored->objectId, $stored->activityId]);
		};

		if ($this->transactions === null) {
			$work();
			return;
		}

		$this->transactions->transaction($work);
	}

	private function publishDeleteDraft(EventBroker $broker, RemoteStatusEventFactory $factory, RemotePost $post, string $occurredAt): void
	{
		$draft = $factory->forDelete($post, $this->streamRecipientIds($post), $occurredAt);
		if ($draft !== null) {
			$broker->publish($draft);
		}
	}

	/**
	 * @param array<string, mixed> $activity
	 * @param list<string>         $identities object and activity ids the Delete covered
	 */
	private function recordTombstones(RemoteActor $actor, array $activity, array $identities): void
	{
		if ($this->remoteTombstones === null) {
			return;
		}

		$activityId = $activity['id'] ?? null;
		if (!is_string($activityId)) {
			return;
		}

		$now = Time::toSecondPrecision($this->clock->now());
		foreach ($identities as $identity) {
			$this->remoteTombstones->record($actor->actorId, $identity, $activityId, $now);
		}
	}

	/**
	 * Whether the actor's own earlier Delete still bars this identity from
	 * being stored. Both the object id and the activity id are checked: a
	 * Delete may legitimately name either one.
	 */
	private function isTombstoned(string $actorId, string $objectId, string $activityId): bool
	{
		if ($this->remoteTombstones === null) {
			return false;
		}

		$now = Time::toSecondPrecision($this->clock->now());

		return $this->remoteTombstones->isDeleted($actorId, $objectId, $now)
			|| $this->remoteTombstones->isDeleted($actorId, $activityId, $now);
	}

	private function requireFollowedContent(RemoteActor $actor): void
	{
		if (!$this->isFollowed($actor)) {
			throw new InboxRejectedException(
				'not_followed',
				'This actor is not followed by a local account.',
			);
		}
	}

	private function isFollowed(RemoteActor $actor): bool
	{
		return $this->following->localUserIdsForActor($actor->actorId) !== [];
	}

	/**
	 * Content changes stay follow-gated, except that an actor may always
	 * update or delete a row it owns: addressed replies and boosts can be
	 * accepted without a follow edge, and their lifecycle must not depend on
	 * one appearing later.
	 */
	private function requireStoredContentAccess(RemoteActor $actor, ?RemotePost $target): void
	{
		if ($this->isFollowed($actor) || ($target !== null && $target->actorId === $actor->actorId)) {
			return;
		}

		throw new InboxRejectedException(
			'not_followed',
			'This actor is not followed by a local account.',
		);
	}

	/**
	 * A reply is addressed when its inReplyTo names something this instance
	 * can verify: one of our own readable posts, or a cached remote post
	 * whose stored audience is public. Anything else keeps the follow gate,
	 * so unsolicited content still cannot be injected.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function requireAddressedReply(RemoteActor $actor, array $activity): void
	{
		$object = $activity['object'] ?? null;
		$inReplyTo = is_array($object) ? $this->referenceTarget($object['inReplyTo'] ?? null) : null;

		if ($inReplyTo !== null) {
			$postId = $this->activities->postIdFromUrl($inReplyTo);
			if ($postId !== null) {
				$parent = $this->posts?->find($postId);
				if ($parent !== null && $this->localPostVisibleTo($parent, $actor)) {
					return;
				}
			} else {
				$parent = $this->remotePosts->findPostByObjectId($inReplyTo)
					?? $this->importRemoteTarget($inReplyTo);
				if ($parent !== null && $parent->audience === Visibility::Public) {
					return;
				}
			}
		}

		$this->requireFollowedContent($actor);
	}

	/**
	 * A boost is addressed when it names a post this instance can verify,
	 * under the same rules as an addressed reply.
	 */
	private function requireAddressedBoost(RemoteActor $actor, string $objectId): void
	{
		$postId = $this->activities->postIdFromUrl($objectId);
		if ($postId !== null) {
			$parent = $this->posts?->find($postId);
			if ($parent !== null && $this->localPostVisibleTo($parent, $actor)) {
				return;
			}
		} else {
			$target = $this->remotePosts->findPostByObjectId($objectId)
				?? $this->importRemoteTarget($objectId);
			if ($target !== null && $target->audience === Visibility::Public) {
				return;
			}
		}

		$this->requireFollowedContent($actor);
	}

	/**
	 * The author's reply rule on a local parent, checked against the signed
	 * remote actor.
	 *
	 * Only a reply to one of our own posts can hit a local rule; a reply into
	 * a remote thread is governed by that origin's policy, which this inbox
	 * does not re-decide. Without the policy service or the post store the
	 * check is skipped — the addressed-reply gate has already run.
	 */
	private function requireReplyAllowed(RemotePost $reply, RemoteActor $actor): void
	{
		if ($this->posts === null || $this->replyPolicies === null || $reply->inReplyToId === null) {
			return;
		}

		$postId = $this->activities->postIdFromUrl($reply->inReplyToId);
		if ($postId === null) {
			return;
		}

		$parent = $this->posts->find($postId);
		if ($parent === null || $parent->isDeleted()) {
			return;
		}

		if (!$this->replyPolicies->allowsRemoteReply($parent, $actor->actorId)) {
			throw new InboxRejectedException(
				'reply_not_allowed',
				$this->replyPolicies->describe($parent->replyRule),
			);
		}
	}

	/**
	 * A reply or boost addressed to a remote object the store does not know
	 * yet still counts as addressed when the object can be fetched from its
	 * origin and proves a public audience. The import is best-effort: any
	 * failure leaves the target unknown and the follow gate decides.
	 */
	private function importRemoteTarget(string $objectId): ?RemotePost
	{
		if ($this->remoteImporter === null) {
			return null;
		}

		try {
			$post = $this->remoteImporter->ensure($objectId);
		} catch (\Throwable) {
			return null;
		}

		if ($post === null) {
			return null;
		}

		// The importer is a host port and stores what it fetches, so the
		// tombstone check happens here: an object its author deleted is
		// removed again and treated as unknown.
		$author = $post->objectAuthorId ?? $post->actorId;
		$now = Time::toSecondPrecision($this->clock->now());
		if ($this->remoteTombstones?->isDeleted($author, $objectId, $now) === true) {
			$this->remotePosts->softDeletePostByObjectId($objectId, $post->actorId, $now);
			$this->remotePosts->softDeleteBoostsByObjectId($objectId, $now);

			return null;
		}

		return $post;
	}

	/**
	 * Whether the actor may legitimately have seen this local post: it is
	 * readable by link, or it is followers-only and the actor is an accepted
	 * follower of the author. The author blocking the actor always denies.
	 */
	private function localPostVisibleTo(Post $post, RemoteActor $actor): bool
	{
		if ($post->isDeleted() || $post->isArchived()) {
			return false;
		}

		if (!$post->visibility->isPubliclyVisible()
			&& ($post->visibility !== Visibility::Followers
				|| !$this->followers->isAcceptedFollower($post->authorId, $actor->actorId))
		) {
			return false;
		}

		return $this->blocks?->findByActor($post->authorId, $actor->actorId) === null;
	}

	/**
	 * The same tolerated reference shape the post factory accepts, but
	 * non-throwing: an unparseable target simply is not addressed.
	 */
	private function referenceTarget(mixed $value): ?string
	{
		// AS2 allows inReplyTo to carry a list of ancestor references; the
		// first resolvable entry is the target, like the post factory.
		if (is_array($value) && array_is_list($value)) {
			foreach ($value as $entry) {
				$id = $this->referenceTarget($entry);
				if ($id !== null) {
					return $id;
				}
			}

			return null;
		}

		$id = is_array($value) ? ($value['id'] ?? $value['@id'] ?? $value['href'] ?? null) : $value;
		if (!is_string($id)) {
			return null;
		}

		$id = trim($id);

		return $id !== '' && mb_strlen($id) <= RemotePost::MAX_ID_LENGTH ? $id : null;
	}

	private function insertRemotePost(RemotePost $post, bool $replace = false): void
	{
		if ($replace) {
			$this->remotePosts->upsert($post);

			return;
		}

		try {
			$this->remotePosts->insert($post);
		} catch (DatabaseException $exception) {
			$stored = $this->remotePosts->findByActivityId($post->activityId);
			if ($stored === null) {
				throw $exception;
			}

			if ($stored->deletedAt === null) {
				throw new InboxRejectedException(
					'replayed_activity',
					'This activity has already been accepted.',
				);
			}

			// A tombstoned row under this activity id is a placeholder an
			// earlier delivery retired, or a post deleted before owner
			// tombstones existed. The peer is delivering the object live, so
			// replace the row instead of rejecting every retry as a replay.
			$this->remotePosts->upsert($post);
		}
	}

	/** @param array<string, mixed> $activity */
	private function persistRemotePostAndStreamEvent(
		RemotePost $post,
		array $activity,
		bool $replace = false,
		?string $followersUrl = null,
		?\Closure $afterPersist = null,
	): void {
		$persist = function () use ($post, $activity, $replace, $followersUrl, $afterPersist): void {
			$this->insertRemotePost($post, $replace);

			// Media import is queued inside the same transaction, so an
			// accepted post can never be visible without its durable job.
			// The worker re-validates the post before any network access.
			$this->remoteMedia?->schedule($post, $activity['object'] ?? null);

			if ($this->eventBroker !== null) {
				$draft = (new RemoteStatusEventFactory())->forCreate(
					$post,
					$activity,
					$this->streamRecipientIds($post),
					$followersUrl,
				);
				if ($draft !== null) {
					$this->eventBroker->publish($draft);
				}
			}

			// Derived stream events — like the parent-side interaction a
			// reply causes — commit or roll back with the post itself.
			$afterPersist?->__invoke();
		};

		if ($this->transactions === null) {
			$persist();
			return;
		}

		$this->transactions->transaction($persist);
	}

	/**
	 * A quote response first, a Follow response second: both use Accept and
	 * Reject, and the embedded object says which request is answered.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function handleFollowOrQuoteResponse(RemoteActor $actor, array $activity, FollowState $state): void
	{
		if ($this->quotes?->handleResponse(
			$actor->actorId,
			$activity,
			$state === FollowState::Accepted ? QuoteState::Accepted : QuoteState::Rejected,
		) === true) {
			return;
		}

		$this->handleFollowResponse($actor, $activity, $state);
	}

	/**
	 * A Move is verified by both actor documents before any follow edge moves.
	 * The activity id is claimed by the replay guard; a duplicate Move returns
	 * without applying a second migration because the row is keyed by it.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function handleMove(RemoteActor $actor, array $activity): void
	{
		if ($this->accountMoves === null) {
			throw new InboxRejectedException(
				'unsupported_activity',
				'Account moves are not configured on this instance.',
			);
		}

		try {
			$this->accountMoves->receive($actor, $activity);
		} catch (AccountMoveException $exception) {
			throw new InboxRejectedException($exception->reason, $exception->getMessage());
		}
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleQuoteRequest(RemoteActor $actor, array $activity): void
	{
		if ($this->quotes === null) {
			throw new InboxRejectedException('unsupported_activity', 'Quote requests are not configured.');
		}

		$this->quotes->handleQuoteRequest($actor->actorId, $actor->inboxUrl, $activity);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleReplyRequest(RemoteActor $actor, array $activity): void
	{
		if ($this->replyRequests === null) {
			throw new InboxRejectedException('unsupported_activity', 'Reply requests are not configured.');
		}

		$this->replyRequests->handleReplyRequest(
			$actor->actorId,
			$actor->sharedInboxUrl ?? $actor->inboxUrl,
			$activity,
		);
	}

	/**
	 * Applies a signed Accept or Reject to an outgoing pending Follow.
	 *
	 * The signer must be the actor the local account followed. When the
	 * original Follow is embedded, its actor and object are checked against
	 * the stored row as well. An unknown or already removed Follow id is a
	 * successful no-op: an Unfollow may have raced the response, and a late
	 * duplicate must not recreate the edge.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function handleFollowResponse(RemoteActor $actor, array $activity, FollowState $state): void
	{
		$object = $activity['object'] ?? null;
		$follow = null;

		if (is_string($object)) {
			$followActivityId = trim($object);
		} elseif (is_array($object)) {
			if (ActivityStreams::typeName($object['type'] ?? null) !== 'Follow') {
				throw new InboxRejectedException('invalid_activity', 'An Accept/Reject needs an embedded Follow or its id.');
			}

			$follow = $object;
			$id = $object['id'] ?? null;
			if (!is_string($id) || trim($id) === '') {
				throw new InboxRejectedException('invalid_activity', 'An embedded Follow needs an id.');
			}

			$followActivityId = trim($id);
		} else {
			throw new InboxRejectedException('invalid_activity', 'An Accept/Reject needs an embedded Follow or its id.');
		}

		if ($followActivityId === '') {
			throw new InboxRejectedException('invalid_activity', 'An Accept/Reject needs a Follow id.');
		}

		$stored = $this->following->findByActivityId($followActivityId);
		if ($stored === null) {
			return;
		}

		if ($stored->actorId !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'Only the followed actor may accept or reject this Follow.',
			);
		}

		if ($follow !== null) {
			$followActor = ActivityStreams::reference($follow['actor'] ?? null);
			$followObject = ActivityStreams::reference($follow['object'] ?? null);

			if (
				$followActor === null
				|| $followActor !== $this->activities->actorId($stored->localUserId)
				|| $followObject === null
				|| $followObject !== $stored->actorId
			) {
				throw new InboxRejectedException(
					'actor_mismatch',
					'The embedded Follow does not belong to this outgoing request.',
				);
			}
		}

		$this->following->respondToFollow($followActivityId, $actor->actorId, $state);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleFollow(RemoteActor $actor, array $activity): void
	{
		$object = ActivityStreams::reference($activity['object'] ?? null);
		if ($object === null) {
			throw new InboxRejectedException('invalid_activity', 'A Follow needs an object actor.');
		}

		$localUserId = $this->localUserFromActorId($object);
		if ($this->inboundBlocks?->isBlocked($localUserId, $actor->actorId) === true) {
			throw new InboxRejectedException('blocked_actor', 'This account blocks the actor.');
		}

		if ($this->followPolicy?->accepts($actor, $localUserId) === false) {
			throw new InboxRejectedException(
				'follow_not_accepted',
				'This account does not accept the Follow.',
			);
		}

		$locked = $this->profiles?->profile($localUserId)?->locked ?? false;

		// The follower edge and its Accept commit together: a queue failure
		// must not leave an accepted edge the peer never answered, because a
		// peer retry would hit the existing-row path and never re-enqueue.
		$accepted = false;
		$work = function () use ($actor, $localUserId, $locked, $activity, &$accepted): void {
			$result = $this->followers->follow(
				new FollowActor(
					$localUserId,
					$actor->actorId,
					$actor->inboxUrl,
					$actor->sharedInboxUrl,
				),
				requiresApproval: $locked,
				followActivity: $activity,
			);

			// A pending request is not a follower yet: it must not receive
			// content or a notification until the owner accepts it.
			if ($result->follower->isPending()) {
				return;
			}

			$accepted = true;

			// Record on every accepted Follow, not only the first edge: the
			// deterministic id makes the write idempotent, and a retry after a
			// notification-storage failure can heal the missing notification.
			$this->notifications?->recordFollow($localUserId, $actor->actorId);

			$accept = $this->activities->acceptFollow($localUserId, $result->follower->id, $activity);

			$this->queue->push(JobType::FEDERATION_DELIVER, [
				'inbox' => $actor->inboxUrl,
				'activity' => $accept,
				'key_id' => $this->activities->keyId($localUserId),
			], subject: JobSubject::account($localUserId));
		};

		if ($this->transactions === null) {
			$work();
		} else {
			$this->transactions->transaction($work);
		}

		if (!$accepted) {
			return;
		}
	}

	/** @param array<string, mixed> $activity */
	private function handleBlock(RemoteActor $actor, array $activity): void
	{
		$object = $activity['object'] ?? null;
		if (is_array($object) && !$this->isActorType($object['type'] ?? null)) {
			throw new InboxRejectedException('invalid_activity', 'A nested Block object must describe an actor.');
		}
		$target = ActivityStreams::reference($object);
		if ($target === null) {
			throw new InboxRejectedException('invalid_activity', 'A Block needs a local actor URI.');
		}
		$localUserId = $this->requireKnownLocalUser(trim($target));
		if ($this->inboundBlocks === null) {
			throw new InboxRejectedException('unsupported_activity', 'Inbound block storage is not configured.');
		}
		$this->inboundBlocks->block($localUserId, $actor->actorId, (string) $activity['id']);
		$this->followers->unfollowByActor($localUserId, $actor->actorId);
		$this->following->unfollow($localUserId, $actor->actorId);
	}

	/** @param array<string, mixed> $block */
	private function undoBlock(RemoteActor $actor, array $block): void
	{
		if (($block['actor'] ?? null) !== $actor->actorId) {
			throw new InboxRejectedException('actor_mismatch', 'An actor may only undo its own Block.');
		}
		$object = $block['object'] ?? null;
		if (is_array($object) && !$this->isActorType($object['type'] ?? null)) {
			throw new InboxRejectedException('invalid_activity', 'A nested Block object must describe an actor.');
		}
		$target = ActivityStreams::reference($object);
		if ($target === null) {
			throw new InboxRejectedException('invalid_activity', 'A Block needs a local actor URI.');
		}
		$activityId = $block['id'] ?? null;
		if (!is_string($activityId) || trim($activityId) === '') {
			throw new InboxRejectedException('invalid_activity', 'An Undo(Block) needs the Block activity id.');
		}
		if ($this->inboundBlocks === null) {
			throw new InboxRejectedException('unsupported_activity', 'Inbound block storage is not configured.');
		}
		$localUserId = $this->requireKnownLocalUser(trim($target));
		$this->inboundBlocks->unblockByActivityId($actor->actorId, trim($activityId), $localUserId);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function handleUndo(RemoteActor $actor, array $activity): void
	{
		$object = $activity['object'] ?? null;

		if (is_string($object)) {
			// Some peers send only the reaction or Announce id. Try the reaction
			// store first: an actor that liked a public post need not be followed,
			// and the Announce handler would refuse it as "not_followed".
			if ($this->reactions !== null && $this->reactions->undoByActivityId($actor, $object)) {
				return;
			}
			if ($this->inboundBlocks?->unblockByActivityId($actor->actorId, trim($object)) === true) {
				return;
			}
			if ($this->undoFollowById($actor, $object)) {
				return;
			}

			$this->undoAnnounceById($actor, $object);

			return;
		}

		$type = is_array($object) ? ActivityStreams::typeName($object['type'] ?? null) : null;

		if ($type === 'Like') {
			$this->requireReactions()->undoLike($actor, $object);

			return;
		}

		if ($type === 'EmojiReact') {
			$this->requireReactions()->undoEmojiReact($actor, $object);

			return;
		}

		if ($type === 'Follow') {
			$this->undoFollow($actor, $object);

			return;
		}

		if ($type === 'Block') {
			$this->undoBlock($actor, $object);

			return;
		}

		if ($type === 'Announce') {
			$this->undoAnnounce($actor, $object);

			return;
		}

		throw new InboxRejectedException(
			'unsupported_activity',
			'Only Undo(Follow), Undo(Block), Undo(Announce), Undo(Like) and Undo(EmojiReact) are supported.',
		);
	}

	private function requireReactions(): ReactionService
	{
		if ($this->reactions === null) {
			throw new InboxRejectedException(
				'unsupported_activity',
				'Reaction storage is not configured on this instance.',
			);
		}

		return $this->reactions;
	}

	/**
	 * @param array<string, mixed> $follow
	 */
	private function undoFollow(RemoteActor $actor, array $follow): void
	{
		$undoneActor = ActivityStreams::reference($follow['actor'] ?? null);
		if ($undoneActor === null || $undoneActor !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'An actor may only undo its own Follow.',
			);
		}

		$target = ActivityStreams::reference($follow['object'] ?? null);
		if ($target === null) {
			throw new InboxRejectedException('invalid_activity', 'A Follow needs an object actor.');
		}

		$localUserId = $this->localUserFromActorId($target);
		$edge = $this->followers->edge($localUserId, $actor->actorId);

		// An Undo for a follow that is already gone is still a successful
		// Undo: the peer's intent is satisfied.
		if ($edge === null) {
			return;
		}

		$followId = $follow['id'] ?? null;
		$storedId = $edge->followActivity['id'] ?? null;
		if (is_string($followId) && trim($followId) !== ''
			&& is_string($storedId) && trim($storedId) !== ''
		) {
			if ($storedId !== trim($followId)) {
				// The named lifecycle is already gone and the edge belongs
				// to a newer Follow; a stale Undo must not delete it.
				return;
			}

			$this->followers->unfollow($localUserId, $edge->id);

			return;
		}

		// An Undo without a usable id — or an edge stored before the
		// activity was kept — can only match on the actor pair.
		$this->followers->unfollowByActor($localUserId, $actor->actorId);
	}

	/**
	 * Handles an Undo whose object is only a Follow activity id.
	 *
	 * @return bool whether a stored edge matched; false lets the caller try
	 *              the Announce interpretation of the same id
	 */
	private function undoFollowById(RemoteActor $actor, string $activityId): bool
	{
		$edge = $this->followers->edgeByFollowActivityId($actor->actorId, trim($activityId));
		if ($edge === null) {
			return false;
		}

		$this->followers->unfollow($edge->localUserId, $edge->id);

		return true;
	}

	/**
	 * @param array<string, mixed> $announce
	 */
	private function undoAnnounce(RemoteActor $actor, array $announce): void
	{
		$actorId = ActivityStreams::reference($announce['actor'] ?? null);
		if ($actorId === null || $actorId !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'An actor may only undo its own Announce.',
			);
		}

		$activityId = $announce['id'] ?? null;
		if (!is_string($activityId) || trim($activityId) === '') {
			throw new InboxRejectedException('invalid_activity', 'An Announce needs an activity id.');
		}

		$this->undoAnnounceById($actor, $activityId);
	}

	private function undoAnnounceById(RemoteActor $actor, string $activityId): void
	{
		$activityId = trim($activityId);
		if ($activityId === '') {
			throw new InboxRejectedException('invalid_activity', 'An Undo needs an Announce id.');
		}

		$stored = $this->remotePosts->findByActivityId($activityId);
		if ($stored === null) {
			// The peer's intended state (no boost) is already true. This also
			// makes a retried Undo after a lost response a successful no-op.
			return;
		}

		if ($stored->kind !== RemotePostKind::Boost) {
			// The id names a post, not an Announce. Never let an Undo(Announce)
			// remove an unrelated stored object.
			return;
		}

		if ($stored->actorId !== $actor->actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'An actor may only undo its own Announce.',
			);
		}

		$deletedAt = Time::toSecondPrecision($this->clock->now());
		$work = function () use ($stored, $activityId, $actor, $deletedAt): void {
			$removed = $this->remotePosts->softDeleteByActivityId(
				$activityId,
				$actor->actorId,
				$deletedAt,
			);
			if (!$removed) {
				return;
			}

			// The boost's create event must be retractable: the undo is the
			// boost's delete, addressed by the same Announce activity id.
			$broker = $this->eventBroker;
			if ($broker !== null) {
				$draft = (new RemoteStatusEventFactory())->forDelete(
					$stored,
					$this->streamRecipientIds($stored),
					Time::format($deletedAt),
				);
				if ($draft !== null) {
					$broker->publish($draft);
				}

				$this->publishBoostInteraction(
					$stored->objectId,
					$actor,
					true,
					Time::format($deletedAt),
				);
			}
		};

		if ($this->transactions === null) {
			$work();
			return;
		}

		$this->transactions->transaction($work);
	}

	/**
	 * Turns a local actor URL back into the account it belongs to.
	 *
	 * Only this instance's own actor URLs are accepted; anything else answers
	 * "unknown object" rather than revealing which other instances exist.
	 */
	private function localUserFromActorId(string $actorId): string
	{
		$prefix = $this->activities->baseUrl() . '/@';

		if (!str_starts_with($actorId, $prefix)) {
			throw new InboxRejectedException('unknown_object', 'The activity does not address a local actor.');
		}

		$encoded = substr($actorId, strlen($prefix));
		if ($encoded === '' || str_contains($encoded, '/')) {
			throw new InboxRejectedException('unknown_object', 'The activity does not address a local actor.');
		}

		$userId = rawurldecode($encoded);
		if (trim($userId) === '') {
			throw new InboxRejectedException('unknown_object', 'The activity does not address a local actor.');
		}

		return $userId;
	}

	private function requireKnownLocalUser(string $actorId): string
	{
		$userId = $this->localUserFromActorId($actorId);
		if ($this->localActors === null || !$this->localActors->has($userId)) {
			throw new InboxRejectedException('unknown_object', 'The activity does not address a known local actor.');
		}

		return $userId;
	}

	private function isActorType(mixed $type): bool
	{
		return in_array(
			ActivityStreams::typeName($type),
			['Person', 'Group', 'Organization', 'Service', 'Application'],
			true,
		);
	}
}
