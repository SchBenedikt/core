<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowerSchema;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDeliverySchema;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\PdoReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionSchema;
use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSchema;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Notification\PdoNotificationRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\FavouriteSchema;
use AlohaSocial\Core\Domain\Post\InMemoryBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPollVoteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPollVoteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\PollVote;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostAccessDeniedException;
use AlohaSocial\Core\Domain\Post\PostConflictException;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\BoostService;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\Federation\FederationDeliveryHandler;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\FollowingBlockedException;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\UpdatePost;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\Assert;

/**
 * One assembly of the social-write surface, built twice.
 *
 * The `pdo` adapter runs every repository on SQLite through the real
 * transaction boundary; the `memory` adapter runs the same services on the
 * in-memory repositories the lightweight hosts use. Both expose identical
 * service objects, so a seeded operation stream replays on each and the
 * observable state is compared — that comparison is what keeps the two
 * adapters interchangeable.
 *
 * Failure injection lives in {@see FlakyJobQueue} (queue pushes inside the
 * write transaction) and {@see FlakyAttachmentRepository} (the media
 * metadata insert). The in-memory adapter has no atomicity boundary, so
 * failure probes run on the PDO world only; the parity stream runs on both.
 */
final class SocialWriteWorld
{
	public const USERS = ['alice', 'bob', 'carol'];

	public const REMOTE_ACTORS = [
		'https://remote.example/users/bob',
		'https://remote.example/users/carol',
		'https://remote.example/users/dave',
	];

	public const REMOTE_OBJECTS = [
		'https://remote.example/notes/1',
		'https://remote.example/notes/2',
		'https://remote.example/notes/3',
		'https://remote.example/notes/4',
	];

	public const REMOTE_INBOX = 'https://remote.example/inbox';

	private const NOW = '2026-11-11T10:00:00Z';

	private ?PdoConnection $connection = null;

	private ?FlakyConnection $connectionProbe = null;

	private ?InMemoryJobQueue $memoryQueue = null;

	/**
	 * The throwaway PostgreSQL schema this world's tables live in, dropped
	 * on destruction. Null on SQLite, where each world owns a private
	 * in-memory database already.
	 */
	private ?string $isolatedSchema = null;

	/** @var array<string, string> post id => author id, every post ever created */
	private array $postAuthors = [];

	/** @var array<string, string> attachment id => owner id */
	private array $attachmentOwners = [];

	/** @var array<string, true> post ids that were created with a poll */
	private array $pollPosts = [];

	/** @var list<string> attachment ids not yet linked to a post or discarded */
	private array $freeAttachments = [];

	private function __construct(
		public readonly string $adapter,
		public readonly PostRepository $posts,
		public readonly PostRevisionRepository $revisions,
		public readonly FlakyAttachmentRepository $attachments,
		public readonly BoostRepository $boosts,
		public readonly FavouriteRepository $favourites,
		public readonly ReactionRepository $reactions,
		public readonly InteractionDeliveryRepository $interactionDeliveries,
		public readonly PollVoteRepository $pollVotes,
		public readonly FollowingRepository $following,
		public readonly FollowerRepository $followers,
		public readonly NotificationRepository $notifications,
		public readonly NotificationService $notificationService,
		public readonly PostService $postService,
		public readonly BoostService $boostService,
		public readonly FollowingService $followingService,
		public readonly ReactionService $reactionService,
		public readonly MediaService $mediaService,
		public readonly LocalRelationshipService $relationships,
		public readonly FlakyJobQueue $queue,
		public readonly FrozenClock $clock,
		public readonly InMemoryBlobStore $blobs,
		public readonly ActivityFactory $activities,
	) {
	}

	public static function pdo(): self
	{
		// SQLite in memory by default. Pointing
		// ALOHASOCIAL_WRITE_TESTS_DSN at a PostgreSQL DSN runs the identical
		// stream against that driver on hosts that provide one. A shared
		// database cannot host every world at once — the suite builds one
		// per replayed operation — so each world gets a private schema and
		// drops it when it is collected.
		$isolated = TestDatabase::dsnPdo();
		$pdo = $isolated['pdo'] ?? new PDO('sqlite::memory:');
		$schema = $isolated['schema'] ?? null;

		$connection = new PdoConnection($pdo);
		PostSchema::create($connection);
		PollSchema::create($connection);
		BoostSchema::create($connection);
		FavouriteSchema::create($connection);
		AttachmentSchema::create($connection);
		ReactionSchema::create($connection);
		FollowingSchema::create($connection);
		FollowerSchema::create($connection);
		RemotePostSchema::create($connection);
		JobSchema::create($connection);
		NotificationSchema::create($connection);
		InteractionDeliverySchema::create($connection);
		// The link table is an additive upgrade on existing installations.
		PostSchema::upgradeLinks($connection);

		$world = self::assemble('pdo', $connection, null);
		$world->isolatedSchema = $schema;

		return $world;
	}

	public function __destruct()
	{
		if ($this->isolatedSchema === null || $this->connection === null) {
			return;
		}

		try {
			$this->connection->execute('DROP SCHEMA ' . $this->isolatedSchema . ' CASCADE');
		} catch (\Throwable) {
			// Cleanup is best-effort: a dead connection must not mask the
			// test result that already ran.
		}
	}

	public static function memory(): self
	{
		return self::assemble('memory', null, new InMemoryPostRepository());
	}

	private static function assemble(
		string $adapter,
		?PdoConnection $connection,
		?InMemoryPostRepository $memoryPosts,
	): self {
		$clock = new FrozenClock(Time::parse(self::NOW));
		$ids = new SequenceIdGenerator();
		$activities = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]));
		$transactions = $connection;
		$connectionProbe = $connection !== null ? new FlakyConnection($connection) : null;

		if ($connection !== null) {
			$posts = new PdoPostRepository($connection);
			$revisions = new PdoPostRevisionRepository($connection);
			$attachmentsInner = new PdoAttachmentRepository($connection);
			$boosts = new PdoBoostRepository($connection);
			$favourites = new PdoFavouriteRepository($connection);
			$reactions = new PdoReactionRepository($connection);
			$interactionDeliveries = new PdoInteractionDeliveryRepository($connection);
			$following = new PdoFollowingRepository($connection);
			$followers = new PdoFollowerRepository($connection);
			$remotePosts = new PdoRemotePostRepository($connection);
			$pollVotes = new PdoPollVoteRepository($connectionProbe ?? $connection);
			$notifications = new PdoNotificationRepository($connection);
			$queue = new PdoJobQueue($connection, $clock, $ids);
		} else {
			assert($memoryPosts !== null);
			$posts = $memoryPosts;
			$revisions = new InMemoryPostRevisionRepository();
			$remotePosts = new InMemoryRemotePostRepository();
			$attachmentsInner = new InMemoryAttachmentRepository($memoryPosts, $remotePosts);
			$boosts = new InMemoryBoostRepository();
			$favourites = new InMemoryFavouriteRepository();
			$reactions = new InMemoryReactionRepository();
			$interactionDeliveries = new InMemoryInteractionDeliveryRepository();
			$following = new InMemoryFollowingRepository();
			$followers = new InMemoryFollowerRepository();
			$pollVotes = new InMemoryPollVoteRepository($memoryPosts);
			$notifications = new InMemoryNotificationRepository();
			$queue = new InMemoryJobQueue($clock, $ids);
		}

		$attachments = new FlakyAttachmentRepository($attachmentsInner);
		$inboxes = new FixedInboxResolver([self::REMOTE_INBOX]);
		$blocks = new InMemoryBlockRepository();
		$inboundBlocks = new InMemoryInboundBlockRepository();
		$mutes = new InMemoryMuteRepository();
		$blobs = new InMemoryBlobStore();
		$remoteActors = new class implements RemoteActorFetcher {
			public function fetch(string $actorId): RemoteActor
			{
				$handle = basename($actorId);

				return new RemoteActor(
					actorId: $actorId,
					keyId: $actorId . '#main-key',
					inboxUrl: 'https://remote.example/users/' . $handle . '/inbox',
					publicKeyPem: 'test-public-key',
				);
			}
		};

		$flakyQueue = new FlakyJobQueue($queue);
		$notificationService = new NotificationService($notifications, $clock);
		$delivery = new FederationDeliveryHandler(new FakeHttpClient(), RsaKeyPair::generate(), $clock, new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])));

		$followingService = new FollowingService(
			following: $following,
			clock: $clock,
			ids: $ids,
			activities: $activities,
			delivery: $delivery,
			queue: $flakyQueue,
			transactions: $transactions,
			inboundBlocks: $inboundBlocks,
		);

		$followerService = new FollowerService($followers, $clock, $ids);
		$relationships = new LocalRelationshipService(
			followers: $followers,
			following: $followingService,
			followerService: $followerService,
			actors: new InMemoryActorDirectory(self::USERS),
			activities: $activities,
			notifications: $notificationService,
		);

		$postService = new PostService(
			posts: $posts,
			attachments: $attachments,
			queue: $flakyQueue,
			inboxes: $inboxes,
			activities: $activities,
			clock: $clock,
			ids: $ids,
			relationships: $relationships,
			notifications: $notificationService,
			transactions: $transactions,
			revisions: $revisions,
			config: new ArrayConfig([]),
		);

		$boostService = new BoostService(
			posts: $postService,
			boosts: $boosts,
			clock: $clock,
			ids: $ids,
			queue: $flakyQueue,
			activities: $activities,
			inboxes: $inboxes,
			transactions: $transactions,
		);

		$reactionService = new ReactionService(
			posts: $posts,
			favourites: $favourites,
			reactions: $reactions,
			followers: $followers,
			following: $following,
			blocks: $blocks,
			activities: $activities,
			queue: $flakyQueue,
			clock: $clock,
			mutes: $mutes,
			remotePosts: $remotePosts,
			inboundBlocks: $inboundBlocks,
			remoteActors: $remoteActors,
			transactions: $transactions,
			interactionDeliveries: $interactionDeliveries,
		);

		$mediaService = new MediaService(
			attachments: $attachments,
			posts: $posts,
			blobs: $blobs,
			images: new GdImageProcessor(),
			config: new ArrayConfig([]),
			clock: $clock,
			ids: $ids,
			remotePosts: $remotePosts,
			probe: new FixedMediaProbe(),
		);

		$world = new self(
			adapter: $adapter,
			posts: $posts,
			revisions: $revisions,
			attachments: $attachments,
			boosts: $boosts,
			favourites: $favourites,
			reactions: $reactions,
			interactionDeliveries: $interactionDeliveries,
			pollVotes: $pollVotes,
			following: $following,
			followers: $followers,
			notifications: $notifications,
			notificationService: $notificationService,
			postService: $postService,
			boostService: $boostService,
			followingService: $followingService,
			reactionService: $reactionService,
			mediaService: $mediaService,
			relationships: $relationships,
			queue: $flakyQueue,
			clock: $clock,
			blobs: $blobs,
			activities: $activities,
		);

		if ($connection !== null) {
			$world->connection = $connection;
			$world->connectionProbe = $connectionProbe;
		} else {
			$world->memoryQueue = $queue;
		}

		$world->seedRemotePosts($remotePosts);

		return $world;
	}

	/**
	 * Applies one operation at its position in the seeded stream.
	 *
	 * Domain refusals are outcomes, not errors: the sequence deliberately
	 * proposes writes a peer could send, and a refused write must leave the
	 * same state on both adapters. Storage failures are not swallowed — a
	 * DatabaseException here is a defect the suite exists to surface, except
	 * inside {@see favourite()} which mirrors the production
	 * insert-then-confirm pattern.
	 */
	public function apply(SocialWriteOp $op, int $index = 0): void
	{
		try {
			$this->dispatch($op, $index);
		} catch (ValidationException | PostNotFoundException | PostAccessDeniedException
			| PostConflictException | ReactionException | FollowingBlockedException) {
			// Refused or lost the optimistic race: no state change is the
			// contract, and the invariants below verify exactly that.
		}
	}

	private function dispatch(SocialWriteOp $op, int $index): void
	{
		switch ($op->kind) {
			case SocialWriteOp::CREATE_POST:
				$this->createPost($op, $index);
				return;

			case SocialWriteOp::EDIT_POST:
				$postId = $this->postTarget($op->targetId, $op->userId, $index, 1);
				if ($postId === null) {
					return;
				}
				$this->postService->edit($op->userId, $postId, new UpdatePost(
					content: $op->content,
					visibility: $op->visibility,
					expectedRevision: null,
				));
				return;

			case SocialWriteOp::DELETE_POST:
				$postId = $this->postTarget($op->targetId, $op->userId, $index, 2);
				if ($postId === null) {
					return;
				}
				$this->postService->delete($op->userId, $postId);
				return;

			case SocialWriteOp::FOLLOW_REMOTE:
				$actorId = $this->tokenTarget($op->targetId, 'actor', $index, 3);
				if ($actorId === null) {
					return;
				}
				$this->followingService->follow($op->userId, $actorId, self::REMOTE_INBOX);
				return;

			case SocialWriteOp::UNFOLLOW_REMOTE:
				$actorId = $this->tokenTarget($op->targetId, 'actor', $index, 4);
				if ($actorId === null) {
					return;
				}
				$this->followingService->unfollow($op->userId, $actorId);
				return;

			case SocialWriteOp::LIKE_REMOTE:
				$objectId = $this->remoteObject($op->aux, $index, 5);
				if ($objectId === null) {
					return;
				}
				$this->reactionService->likeRemote($op->userId, $objectId);
				return;

			case SocialWriteOp::UNLIKE_REMOTE:
				$objectId = $this->remoteObject($op->aux, $index, 6);
				if ($objectId === null) {
					return;
				}
				$this->reactionService->unlikeRemote($op->userId, $objectId);
				return;

			case SocialWriteOp::BOOST_REMOTE:
				$objectId = $this->remoteObject($op->aux, $index, 7);
				if ($objectId === null) {
					return;
				}
				$this->reactionService->boostRemote($op->userId, $objectId);
				return;

			case SocialWriteOp::UNBOOST_REMOTE:
				$objectId = $this->remoteObject($op->aux, $index, 8);
				if ($objectId === null) {
					return;
				}
				$this->reactionService->unboostRemote($op->userId, $objectId);
				return;

			case SocialWriteOp::BOOST_LOCAL:
				$postId = $this->postTarget($op->targetId, $op->userId, $index, 9);
				if ($postId === null) {
					return;
				}
				$this->boostService->boost($op->userId, $postId);
				return;

			case SocialWriteOp::UNBOOST_LOCAL:
				$postId = $this->postTarget($op->targetId, $op->userId, $index, 10);
				if ($postId === null) {
					return;
				}
				$this->boostService->unboost($op->userId, $postId);
				return;

			case SocialWriteOp::FAVOURITE:
				$postId = $this->postTarget($op->targetId, $op->userId, $index, 11);
				if ($postId === null) {
					return;
				}
				$this->favourite($op->userId, $postId);
				return;

			case SocialWriteOp::UNFAVOURITE:
				$postId = $this->postTarget($op->targetId, $op->userId, $index, 12);
				if ($postId === null) {
					return;
				}
				$this->favourites->remove($op->userId, $postId);
				return;

			case SocialWriteOp::VOTE_POLL:
				$postId = $this->postTarget('poll', $op->userId, $index, 13);
				if ($postId === null) {
					return;
				}
				$this->votePoll($op->userId, $postId, $op->positions);
				return;

			case SocialWriteOp::UPLOAD_MEDIA:
				$attachment = $this->mediaService->upload(
					$op->userId,
					'mp3-bytes-' . $index,
					declaredMimeType: 'audio/mpeg',
				);
				$this->attachmentOwners[$attachment->id] = $attachment->ownerId;
				$this->freeAttachments[] = $attachment->id;
				return;

			case SocialWriteOp::DISCARD_MEDIA:
				$attachmentId = $this->tokenTarget($op->targetId, 'attachment', $index, 14);
				$attachment = $attachmentId === null ? null : $this->attachments->find($attachmentId);
				if ($attachment === null) {
					return;
				}
				$this->mediaService->discard($attachment);
				if ($this->attachments->find($attachment->id) === null) {
					unset($this->attachmentOwners[$attachment->id]);
					$this->freeAttachments = array_values(array_filter(
						$this->freeAttachments,
						static fn (string $id): bool => $id !== $attachment->id,
					));
				}
				return;

			case SocialWriteOp::FOLLOW_LOCAL:
				$targetId = $this->otherUser($op->userId, $index, 15);
				if ($targetId === null) {
					return;
				}
				$this->relationships->follow($op->userId, $targetId);
				return;

			case SocialWriteOp::UNFOLLOW_LOCAL:
				$targetId = $this->otherUser($op->userId, $index, 16);
				if ($targetId === null) {
					return;
				}
				$this->relationships->unfollow($op->userId, $targetId);
				return;
		}
	}

	private function createPost(SocialWriteOp $op, int $index): void
	{
		$attachmentIds = [];
		if ($op->withAttachment) {
			$free = $this->freeAttachmentsFor($op->userId);
			foreach ($free as $position => $id) {
				if (($index + $position) % 2 === 0) {
					$attachmentIds[] = $id;
				}
				if (count($attachmentIds) >= 2) {
					break;
				}
			}
		}

		$poll = null;
		if ($op->withPoll) {
			$poll = new Poll(
				options: [new PollOption('yes'), new PollOption('no'), new PollOption('maybe')],
				multiple: false,
				hideTotals: false,
				expiresAt: $this->clock->now()->modify('+2 hours'),
			);
		}

		$replyTo = $this->postTarget($op->targetId, $op->userId, $index, 17);
		$recipientIds = [];
		if ($op->visibility === Visibility::Direct) {
			$recipient = $this->otherUser($op->userId, $index, 18);
			if ($recipient === null) {
				return;
			}
			$recipientIds = [$recipient];
		}

		$post = $this->postService->create(new CreatePost(
			authorId: $op->userId,
			content: $op->content ?? ('seeded write ' . $index),
			visibility: $op->visibility ?? Visibility::Public,
			attachmentIds: $attachmentIds,
			poll: $poll,
			recipientIds: $recipientIds,
			inReplyToId: $replyTo,
			language: 'en',
		));

		$this->postAuthors[$post->id] = $post->authorId;
		if ($post->poll !== null) {
			$this->pollPosts[$post->id] = true;
		}
		foreach ($attachmentIds as $id) {
			$this->freeAttachments = array_values(array_diff($this->freeAttachments, [$id]));
		}
	}

	/**
	 * The local favourite write, mirrored from the Mastodon path: a stored
	 * row is the idempotent answer, and the author's notification is a
	 * best-effort side effect with a deterministic id.
	 */
	private function favourite(string $userId, string $postId): void
	{
		$post = $this->posts->find($postId);
		if ($post === null || $post->isDeleted()) {
			return;
		}

		try {
			$this->favourites->insert(new Favourite(
				userId: $userId,
				postId: $postId,
				createdAt: $this->clock->now(),
			));
		} catch (DatabaseException $exception) {
			if (!$this->favourites->exists($userId, $postId)) {
				throw $exception;
			}
		}

		if ($post->authorId !== $userId) {
			$this->notificationService->recordFavourite($post->authorId, $userId, $postId);
		}
	}

	private function votePoll(string $userId, string $postId, ?array $positions): void
	{
		$post = $this->posts->find($postId);
		if ($post === null || $post->poll === null || $post->isDeleted()) {
			return;
		}

		$optionCount = count($post->poll->options);
		$selected = [];
		foreach ($positions ?? [0] as $position) {
			if ($position >= 0 && $position < $optionCount && !in_array($position, $selected, true)) {
				$selected[] = $position;
			}
		}
		if ($selected === []) {
			return;
		}
		if (!$post->poll->multiple) {
			$selected = [reset($selected)];
		}

		if ($this->pollVotes->find($postId, $userId) !== null) {
			return;
		}

		$this->pollVotes->insert(new PollVote(
			postId: $postId,
			userId: $userId,
			positions: array_values($selected),
			createdAt: $this->clock->now(),
		));
	}

	/** @return list<string> */
	private function freeAttachmentsFor(string $ownerId): array
	{
		return array_values(array_filter(
			$this->freeAttachments,
			fn (string $id): bool => ($this->attachmentOwners[$id] ?? null) === $ownerId,
		));
	}

	private function seedRemotePosts(RemotePostRepository $remotePosts): void
	{
		foreach (self::REMOTE_OBJECTS as $index => $objectId) {
			$remotePosts->insert(new RemotePost(
				activityId: 'https://remote.example/activities/' . ($index + 1),
				objectId: $objectId,
				actorId: self::REMOTE_ACTORS[$index % count(self::REMOTE_ACTORS)],
				kind: RemotePostKind::Post,
				content: 'Remote post ' . ($index + 1),
				contentWarning: null,
				publishedAt: Time::parse(self::NOW),
				audience: Visibility::Public,
			));
		}
	}

	/**
	 * Arms the queue so the next applied operation fails at the given
	 * 1-based push. Pass null to disarm.
	 */
	public function expectQueueFailureAt(?int $push): void
	{
		$this->queue->arm($push);
	}

	/** How many queue pushes the last armed window recorded. */
	public function queuePushes(): int
	{
		return $this->queue->pushes();
	}

	/**
	 * Arms the poll vote connection so the next applied operation fails at
	 * the given 1-based write statement inside its transaction. PDO worlds
	 * only; pass null to disarm.
	 */
	public function expectStatementFailureAt(?int $execute): void
	{
		assert($this->connectionProbe !== null);

		$this->connectionProbe->armExecuteFailure($execute);
	}

	/** @return list<string> live post ids */
	public function livePostIds(): array
	{
		$live = [];
		foreach (array_keys($this->postAuthors) as $postId) {
			if ($this->posts->find($postId)?->isDeleted() === false) {
				$live[] = $postId;
			}
		}

		return $live;
	}

	/** @return list<Post> live posts a viewer may legally see */
	public function visiblePostsFor(string $viewerId): array
	{
		$visible = [];
		foreach ($this->livePostIds() as $postId) {
			try {
				$visible[] = $this->postService->getVisible($postId, $viewerId);
			} catch (PostNotFoundException) {
			}
		}

		return $visible;
	}

	/** @return list<string> post ids whose visibility allows a local boost */
	public function boostablePostIds(): array
	{
		$boostable = [];
		foreach ($this->livePostIds() as $postId) {
			$visibility = $this->posts->find($postId)?->visibility;
			if ($visibility === Visibility::Public || $visibility === Visibility::Unlisted) {
				$boostable[] = $postId;
			}
		}

		return $boostable;
	}

	/** @return list<string> post ids that still carry a live poll */
	public function pollPostIds(): array
	{
		$polls = [];
		foreach (array_keys($this->pollPosts) as $postId) {
			$post = $this->posts->find($postId);
			if ($post !== null && !$post->isDeleted() && $post->poll !== null) {
				$polls[] = $postId;
			}
		}

		return $polls;
	}

	public function isLocalFollower(string $followerId, string $targetId): bool
	{
		return $this->relationships->isLocalFollower($followerId, $targetId);
	}

	public function followEdge(string $userId, string $actorId): ?FollowedActor
	{
		return $this->following->find($userId, $actorId);
	}

	public function localEdge(string $followerId, string $targetId): ?Follower
	{
		return $this->followers->findByActor($targetId, $this->activities->actorId($followerId));
	}

	public function attachmentExists(string $id): bool
	{
		return $this->attachments->find($id) !== null;
	}

	public function blobPaths(): array
	{
		return $this->blobs->list();
	}

	/**
	 * The canonical observable state, identical on both adapters.
	 *
	 * @return array<string, mixed>
	 */
	public function snapshot(): array
	{
		$postIds = array_keys($this->postAuthors);
		sort($postIds);

		$posts = [];
		foreach ($postIds as $postId) {
			$post = $this->posts->find($postId);
			if ($post === null) {
				$posts[$postId] = null;
				continue;
			}
			$posts[$postId] = [
				'author' => $post->authorId,
				'content' => $post->content,
				'visibility' => $post->visibility->value,
				'deleted' => $post->isDeleted(),
				'revision' => $post->revision,
				'edited' => $post->editedAt !== null,
				'reply_to' => $post->inReplyToId,
				'attachments' => $post->attachmentIds,
				'recipients' => $post->recipientIds,
				'poll' => $post->poll === null ? null : [
					'options' => array_map(
						static fn (PollOption $option): string => $option->title . ':' . $option->votesCount,
						$post->poll->options,
					),
					'votes' => $post->poll->votesCount,
					'voters' => $post->poll->votersCount,
				],
				'language' => $post->language,
			];
		}

		$boosts = [];
		$favourites = [];
		foreach (self::USERS as $userId) {
			foreach ($postIds as $postId) {
				if ($this->boosts->exists($userId, $postId)) {
					$boosts[] = $userId . '→' . $postId;
				}
				if ($this->favourites->exists($userId, $postId)) {
					$favourites[] = $userId . '→' . $postId;
				}
			}
		}
		sort($boosts);
		sort($favourites);

		$follows = [];
		$localFollows = [];
		foreach (self::USERS as $userId) {
			foreach (self::REMOTE_ACTORS as $actorId) {
				$edge = $this->following->find($userId, $actorId);
				$follows[$userId . '→' . $actorId] = $edge === null
					? null
					: $edge->state->value . '|' . $edge->inboxUrl;
			}
			foreach (self::USERS as $targetId) {
				if ($targetId === $userId) {
					continue;
				}
				$edge = $this->localEdge($userId, $targetId);
				$localFollows[$userId . '→' . $targetId] = $edge === null
					? null
					: ($edge->local ? 'local' : 'remote') . '|' . $edge->state->value;
			}
		}
		ksort($follows);
		ksort($localFollows);

		$reactions = [];
		foreach (self::USERS as $userId) {
			foreach ($this->reactions->forSubject(
				ReactionDirection::Out,
				$userId,
				self::REMOTE_OBJECTS,
			) as $byObject) {
				foreach ($byObject as $reaction) {
					$reactions[] = $userId . '→' . $reaction->objectId . '|' . $reaction->kind->value
						. '|' . ($reaction->emoji ?? '');
				}
			}
		}
		sort($reactions);

		$pollVotes = [];
		foreach ($this->pollPostIds() as $postId) {
			foreach (self::USERS as $userId) {
				$vote = $this->pollVotes->find($postId, $userId);
				if ($vote !== null) {
					$pollVotes[] = $userId . '→' . $postId . '|' . implode(',', $vote->positions);
				}
			}
		}
		sort($pollVotes);

		$attachments = [];
		foreach ($this->attachments->findMany(array_keys($this->attachmentOwners)) as $id => $attachment) {
			$attachments[$id] = $attachment->ownerId . '|' . $attachment->mimeType;
		}
		ksort($attachments);

		$notifications = [];
		foreach (self::USERS as $recipientId) {
			foreach ($this->notifications->listFor($recipientId, 500, includeRead: true) as $notification) {
				$notifications[] = $recipientId . '←' . $notification->actorId . '|'
					. $notification->type->value . '|' . ($notification->postId ?? '');
			}
		}
		sort($notifications);

		$interactionDeliveries = [];
		foreach (self::USERS as $userId) {
			foreach ($this->interactionDeliveries->forSubject($userId, null, 500) as $delivery) {
				$interactionDeliveries[] = $userId . '→' . $delivery->jobId . '|'
					. $delivery->activityType . '|' . $delivery->state->value . '|'
					. $delivery->attempts;
			}
		}
		sort($interactionDeliveries);

		return [
			'posts' => $posts,
			'boosts' => $boosts,
			'favourites' => $favourites,
			'follows' => $follows,
			'local_follows' => $localFollows,
			'reactions' => $reactions,
			'poll_votes' => $pollVotes,
			'attachments' => $attachments,
			'notifications' => $notifications,
			'interaction_deliveries' => $interactionDeliveries,
			'jobs' => $this->jobTypes(),
		];
	}

	/**
	 * The invariants every social write must preserve, checked through the
	 * public repository surface so they hold on both adapters.
	 */
	public function assertInvariants(string $context): void
	{
		$postIds = array_keys($this->postAuthors);

		$live = [];
		$deleted = [];
		foreach ($postIds as $postId) {
			$post = $this->posts->find($postId);
			Assert::assertNotNull($post, $context . ': post ' . $postId . ' lost its row');
			if ($post->isDeleted()) {
				$deleted[] = $postId;
			} else {
				$live[] = $postId;
			}
		}

		// Tombstones: a deleted post keeps its row and its metadata but leaves
		// every discovery surface and refuses further writes.
		$timelineIds = array_map(
			static fn (Post $post): string => $post->id,
			$this->posts->publicTimeline(500),
		);
		foreach ($deleted as $postId) {
			Assert::assertNotContains(
				$postId,
				$timelineIds,
				$context . ': deleted post ' . $postId . ' is still listed publicly',
			);
			try {
				$this->postService->edit(
					(string) $this->postAuthors[$postId],
					$postId,
					new UpdatePost(content: 'must not apply'),
				);
				Assert::fail($context . ': edit revived tombstoned post ' . $postId);
			} catch (PostNotFoundException) {
			}
		}

		// Reply counters equal the live reply set, per parent and in batch.
		$expectedReplies = array_fill_keys($postIds, 0);
		foreach ($live as $postId) {
			$parent = $this->posts->find($postId)?->inReplyToId;
			if ($parent !== null && isset($expectedReplies[$parent])) {
				$expectedReplies[$parent]++;
			}
		}
		foreach ($postIds as $postId) {
			Assert::assertSame(
				$expectedReplies[$postId],
				$this->posts->replyCount($postId),
				$context . ': replyCount drifted for ' . $postId,
			);
		}
		$batch = $this->posts->replyCountsForPosts($postIds);
		foreach ($postIds as $postId) {
			Assert::assertSame(
				$expectedReplies[$postId],
				$batch[$postId] ?? 0,
				$context . ': batched replyCountsForPosts drifted for ' . $postId,
			);
		}

		// Boost and favourite counters agree with the stored edges.
		foreach ($postIds as $postId) {
			$expectedBoosts = 0;
			$expectedFavourites = 0;
			foreach (self::USERS as $userId) {
				$expectedBoosts += $this->boosts->exists($userId, $postId) ? 1 : 0;
				$expectedFavourites += $this->favourites->exists($userId, $postId) ? 1 : 0;
			}
			Assert::assertSame(
				$expectedBoosts,
				$this->boosts->countForPost($postId),
				$context . ': boost count drifted for ' . $postId,
			);
			Assert::assertCount(
				$expectedBoosts,
				$this->boosts->forPost($postId),
				$context . ': boost rows drifted for ' . $postId,
			);
			Assert::assertSame(
				$expectedFavourites,
				$this->favourites->countForPost($postId),
				$context . ': favourite count drifted for ' . $postId,
			);
		}

		// Remote reaction counters equal the stored outbound rows.
		foreach (self::REMOTE_OBJECTS as $objectId) {
			foreach ([ReactionKind::Like, ReactionKind::Boost] as $kind) {
				$expected = 0;
				foreach (self::USERS as $userId) {
					if ($this->reactions->find(
						ReactionDirection::Out,
						$userId,
						$objectId,
						$kind,
						null,
					) !== null) {
						$expected++;
					}
				}
				$counts = $this->reactions->countsForObjects(
					ReactionDirection::Out,
					[$objectId],
					$kind,
				);
				Assert::assertSame(
					$expected,
					$counts[$objectId] ?? 0,
					$context . ': ' . $kind->value . ' count drifted for ' . $objectId,
				);
			}
		}

		// Follow edges: the pair lookup agrees with the per-user listings and
		// no (user, actor) pair is stored twice.
		foreach (self::USERS as $userId) {
			$edges = [];
			foreach (self::REMOTE_ACTORS as $actorId) {
				$edge = $this->following->find($userId, $actorId);
				if ($edge !== null) {
					Assert::assertSame(
						$userId,
						$edge->localUserId,
						$context . ': follow edge points at the wrong account',
					);
					Assert::assertSame(
						$actorId,
						$edge->actorId,
						$context . ': follow edge points at the wrong actor',
					);
					$edges[] = $actorId;
				}
			}
			Assert::assertSame(
				array_values(array_unique($edges)),
				$edges,
				$context . ': duplicate follow edge for ' . $userId,
			);
			$listed = $this->following->actorIds($userId);
			Assert::assertSame(
				array_values(array_unique($listed)),
				$listed,
				$context . ': duplicate actor id listed for ' . $userId,
			);
		}

		// Local follow edges resolve through the follower graph, and the
		// pair lookup agrees with the service-level predicate.
		foreach (self::USERS as $userId) {
			foreach (self::USERS as $targetId) {
				if ($userId === $targetId) {
					continue;
				}
				$edge = $this->localEdge($userId, $targetId);
				Assert::assertSame(
					$edge?->local === true,
					$this->relationships->isLocalFollower($userId, $targetId),
					$context . ': isLocalFollower disagrees with the stored edge',
				);
			}
		}

		// Post attachments resolve to stored media rows.
		$storedAttachments = $this->attachments->findMany(array_keys($this->attachmentOwners));
		foreach ($postIds as $postId) {
			$post = $this->posts->find($postId);
			Assert::assertNotNull($post);
			foreach ($post->attachmentIds as $attachmentId) {
				Assert::assertArrayHasKey(
					$attachmentId,
					$storedAttachments,
					$context . ': post ' . $postId . ' references missing attachment ' . $attachmentId,
				);
			}
		}

		// Every poll vote names a live poll post and valid option positions,
		// and the denormalized counts equal the stored votes.
		foreach ($this->pollPostIds() as $postId) {
			$post = $this->posts->find($postId);
			Assert::assertNotNull($post);
			Assert::assertNotNull($post->poll);
			$optionCount = count($post->poll->options);
			$tally = array_fill(0, $optionCount, 0);
			$voters = 0;
			foreach (self::USERS as $userId) {
				$vote = $this->pollVotes->find($postId, $userId);
				if ($vote === null) {
					continue;
				}
				$voters++;
				Assert::assertSame(
					$postId,
					$vote->postId,
					$context . ': poll vote points at the wrong post',
				);
				foreach ($vote->positions as $position) {
					Assert::assertGreaterThanOrEqual(0, $position);
					Assert::assertLessThan($optionCount, $position);
					$tally[$position]++;
				}
			}
			Assert::assertSame(
				$voters,
				$post->poll->votersCount,
				$context . ': poll votersCount drifted for ' . $postId,
			);
			Assert::assertSame(
				array_sum($tally),
				$post->poll->votesCount,
				$context . ': poll votesCount drifted for ' . $postId,
			);
			foreach ($post->poll->options as $position => $option) {
				Assert::assertSame(
					$tally[$position],
					$option->votesCount,
					$context . ': poll option ' . $position . ' count drifted for ' . $postId,
				);
			}
		}

		// A favourite by somebody else always left its deterministic
		// notification for the author.
		foreach ($postIds as $postId) {
			$post = $this->posts->find($postId);
			Assert::assertNotNull($post);
			foreach (self::USERS as $userId) {
				if ($userId === $post->authorId || !$this->favourites->exists($userId, $postId)) {
					continue;
				}
				$found = false;
				foreach ($this->notifications->listFor($post->authorId, 500, includeRead: true) as $notification) {
					if ($notification->type === NotificationType::Favourite
						&& $notification->actorId === $userId
						&& $notification->postId === $postId) {
						$found = true;
						break;
					}
				}
				Assert::assertTrue(
					$found,
					$context . ': favourite ' . $userId . '→' . $postId . ' lost its notification',
				);
			}
		}

		// The queue never dead-letters on its own and holds no negative count.
		Assert::assertSame(0, $this->queue->deadLetterCount(), $context . ': unexpected dead letters');
		Assert::assertGreaterThanOrEqual(0, $this->queue->pendingCount());
	}

	/**
	 * Resolves a post token to a concrete post id, or null when the token
	 * cannot be satisfied by the current state (the op is then skipped).
	 * The pick is a pure function of the op index and salt, so every
	 * adapter — and every failure-injection replay — resolves identically.
	 */
	private function postTarget(?string $token, string $userId, int $index, int $salt): ?string
	{
		if ($token === null || $token === 'none') {
			return null;
		}

		$candidates = match ($token) {
			'self' => array_values(array_filter(
				$this->livePostIds(),
				fn (string $id): bool => $this->postAuthors[$id] === $userId,
			)),
			'other' => array_values(array_filter(
				$this->livePostIds(),
				fn (string $id): bool => $this->postAuthors[$id] !== $userId,
			)),
			'poll' => $this->pollPostIds(),
			'any', 'reply' => $this->livePostIds(),
			default => null,
		};

		if ($candidates === null || $candidates === []) {
			return null;
		}

		return $candidates[($index * 7 + $salt * 13) % count($candidates)];
	}

	private function remoteObject(?string $token, int $index, int $salt): ?string
	{
		if ($token === null) {
			return null;
		}
		if (str_starts_with($token, 'remote:') && $token !== 'remote:any') {
			$offset = (int) substr($token, 7);

			return self::REMOTE_OBJECTS[$offset % count(self::REMOTE_OBJECTS)];
		}

		return self::REMOTE_OBJECTS[($index * 5 + $salt) % count(self::REMOTE_OBJECTS)];
	}

	private function tokenTarget(?string $token, string $kind, int $index, int $salt): ?string
	{
		if ($token === null) {
			return null;
		}

		return match ($kind) {
			'actor' => self::REMOTE_ACTORS[($index + $salt) % count(self::REMOTE_ACTORS)],
			'attachment' => $this->pick($this->freeAttachments, $index, $salt),
			default => null,
		};
	}

	private function otherUser(string $userId, int $index, int $salt): ?string
	{
		$others = array_values(array_diff(self::USERS, [$userId]));

		return $others[($index + $salt) % count($others)];
	}

	/** @param list<string> $items */
	private function pick(array $items, int $index, int $salt): ?string
	{
		if ($items === []) {
			return null;
		}

		return $items[($index + $salt) % count($items)];
	}

	/** @return list<string> job types currently queued */
	private function jobTypes(): array
	{
		if ($this->connection !== null) {
			$rows = $this->connection->fetchAll(
				'SELECT type FROM ' . JobSchema::TABLE
				. ' WHERE dead_at IS NULL AND reserved_at IS NULL',
			);
			$types = array_map(static fn (array $row): string => (string) $row['type'], $rows);
		} else {
			assert($this->memoryQueue !== null);
			$types = array_map(
				static fn (Job $job): string => $job->type,
				$this->memoryQueue->pending(),
			);
		}
		sort($types);

		return $types;
	}
}
