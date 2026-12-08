<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteAudienceRefresher;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotals;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Moderation\InMemoryModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\RejectingJobQueue;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function count;

/**
 * The outbound half: a local account likes or reacts to a stored remote post.
 *
 * The remote post is always one this instance fetched, and the local account
 * must follow its author. That is the access rule: the core does not invent an
 * inbox for an actor it has no edge to. The inbox itself is resolved live at
 * write time (resolver, then actor fetch), with the stored follow edge only
 * as a fallback — see RemoteReactionReplyParityTest.
 */
final class RemoteReactionTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private const OBJECT = 'https://remote.example/notes/9';

	private FrozenClock $clock;

	private InMemoryReactionRepository $reactions;

	private InMemoryPostRepository $posts;

	private InMemoryFollowerRepository $followers;

	private InMemoryFollowingRepository $following;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryBlockRepository $blocks;

	private InMemoryJobQueue $queue;

	private ActivityFactory $activities;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->reactions = new InMemoryReactionRepository();
		$this->posts = new InMemoryPostRepository();
		$this->followers = new InMemoryFollowerRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->queue = new InMemoryJobQueue($this->clock, new RandomIdGenerator());
		$this->activities = new ActivityFactory(new ArrayConfig([InstanceInfo::CONFIG_APP => [
			'instance.url' => 'https://social.example',
		]]));
		$this->seedFollow();
		$this->seedRemotePost();
	}

	public function testALocalFavouriteOfARemotePostQueuesASignedLike(): void
	{
		$interaction = $this->service()->likeRemote('alice', self::OBJECT);

		self::assertTrue($interaction['viewer']['favourited']);
		self::assertSame(1, $interaction['favourites_count']);
		self::assertNotNull($this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null));

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame(JobType::FEDERATION_DELIVER, $jobs[0]->type);
		self::assertSame(self::INBOX, $jobs[0]->payload['inbox']);
		self::assertSame('Like', $jobs[0]->payload['activity']['type']);
		self::assertSame('https://social.example/@alice#main-key', $jobs[0]->payload['key_id']);
		self::assertSame(self::OBJECT, $jobs[0]->payload['activity']['object']);
		$stored = $this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null);
		self::assertNotNull($stored);
		self::assertSame($stored->activityId, $jobs[0]->payload['activity']['id']);
	}

	public function testLikingTwiceDoesNotQueueASecondLike(): void
	{
		$this->service()->likeRemote('alice', self::OBJECT);
		$this->service()->likeRemote('alice', self::OBJECT);

		self::assertCount(1, $this->queue->reserve(10, $this->clock->now()));
	}

	public function testALikeForASuspendedAuthorIsRecordedButNotDelivered(): void
	{
		$actions = new InMemoryModerationActionRepository();
		$actions->insert(new ModerationAction(
			'm1',
			ModerationActionKind::SuspendActor,
			self::ACTOR,
			null,
			'admin',
			null,
			$this->clock->now(),
		));

		$interaction = $this->service(moderation: new StoredModerationPolicy($actions))
			->likeRemote('alice', self::OBJECT);

		self::assertTrue($interaction['viewer']['favourited']);
		self::assertNotNull($this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null));
		self::assertCount(0, $this->queue->reserve(10, $this->clock->now()));
	}

	public function testALikeForASilencedAuthorIsStillDelivered(): void
	{
		$actions = new InMemoryModerationActionRepository();
		$actions->insert(new ModerationAction(
			'm1',
			ModerationActionKind::SilenceActor,
			self::ACTOR,
			null,
			'admin',
			null,
			$this->clock->now(),
		));

		$this->service(moderation: new StoredModerationPolicy($actions))
			->likeRemote('alice', self::OBJECT);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame(JobType::FEDERATION_DELIVER, $jobs[0]->type);
	}

	public function testUnlikingQueuesAnUndoThatEmbedsTheLike(): void
	{
		$service = $this->service();
		$service->likeRemote('alice', self::OBJECT);
		$likeActivityId = $this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		)?->activityId;
		$this->queue->reserve(10, $this->clock->now());

		$interaction = $service->unlikeRemote('alice', self::OBJECT);

		self::assertFalse($interaction['viewer']['favourited']);
		self::assertNull($this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null));

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame('Undo', $jobs[0]->payload['activity']['type']);
		self::assertSame('Like', $jobs[0]->payload['activity']['object']['type']);
		self::assertSame($likeActivityId, $jobs[0]->payload['activity']['object']['id']);
		self::assertSame($likeActivityId . '/undo', $jobs[0]->payload['activity']['id']);
	}

	public function testOutboundInteractionJobsCarryAFreshnessGuard(): void
	{
		$service = $this->service();
		$service->likeRemote('alice', self::OBJECT);
		$like = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $like);

		$stored = $this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null);
		self::assertNotNull($stored);
		self::assertSame(
			[
				'type' => 'reaction',
				'subject_id' => 'alice',
				'object_id' => self::OBJECT,
				'kind' => 'like',
				'emoji' => null,
				'activity_id' => $stored->activityId,
				'operation' => 'add',
			],
			$like[0]->payload['guard'],
		);

		$service->unlikeRemote('alice', self::OBJECT);
		$undo = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $undo);
		self::assertSame(
			[
				'type' => 'reaction',
				'subject_id' => 'alice',
				'object_id' => self::OBJECT,
				'kind' => 'like',
				'emoji' => null,
				'activity_id' => $stored->activityId,
				'operation' => 'undo',
			],
			$undo[0]->payload['guard'],
		);
	}

	public function testUnlikingAnAbsentLikeSendsNothing(): void
	{
		$interaction = $this->service()->unlikeRemote('alice', self::OBJECT);

		self::assertFalse($interaction['viewer']['favourited']);
		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));
	}

	public function testRemoteBoostIsIdempotentAndUndoEmbedsTheAnnounce(): void
	{
		$service = $this->service();
		$first = $service->boostRemote('alice', self::OBJECT);
		$second = $service->boostRemote('alice', self::OBJECT);
		self::assertTrue($first['viewer']['reblogged']);
		self::assertTrue($second['viewer']['reblogged']);
		self::assertSame(1, $second['reblogs_count']);
		self::assertNotNull($this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Boost, null));

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame('Announce', $jobs[0]->payload['activity']['type']);
		self::assertSame(self::OBJECT, $jobs[0]->payload['activity']['object']);

		$undone = $service->unboostRemote('alice', self::OBJECT);
		self::assertFalse($undone['viewer']['reblogged']);
		$undoJobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $undoJobs);
		self::assertSame('Undo', $undoJobs[0]->payload['activity']['type']);
		self::assertSame('Announce', $undoJobs[0]->payload['activity']['object']['type']);
		self::assertSame($jobs[0]->payload['activity']['id'], $undoJobs[0]->payload['activity']['object']['id']);

		$this->clock->advance(1);
		$service->boostRemote('alice', self::OBJECT);
		$reboostJobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $reboostJobs);
		self::assertNotSame($jobs[0]->payload['activity']['id'], $reboostJobs[0]->payload['activity']['id']);
	}

	public function testAnEmojiReactionQueuesAnEmojiReactAndItsUndo(): void
	{
		$service = $this->service();
		$interaction = $service->reactToRemote('alice', self::OBJECT, '❤');

		self::assertSame([['emoji' => '❤', 'count' => 1]], $interaction['emoji_reactions']);
		self::assertSame(['❤'], $interaction['viewer']['reactions']);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame('EmojiReact', $jobs[0]->payload['activity']['type']);
		self::assertSame('❤', $jobs[0]->payload['activity']['content']);

		$interaction = $service->unreactFromRemote('alice', self::OBJECT, '❤');

		self::assertSame([], $interaction['emoji_reactions']);
		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame('Undo', $jobs[0]->payload['activity']['type']);
		self::assertSame('EmojiReact', $jobs[0]->payload['activity']['object']['type']);
	}

	public function testLikesAndEmojiStaySeparateInTheOutboundView(): void
	{
		$service = $this->service();
		$service->likeRemote('alice', self::OBJECT);
		$service->reactToRemote('alice', self::OBJECT, '❤');

		$interaction = $service->reactToRemote('alice', self::OBJECT, '🎉');

		self::assertSame(1, $interaction['favourites_count']);
		self::assertSame(
			[['emoji' => '❤', 'count' => 1], ['emoji' => '🎉', 'count' => 1]],
			$interaction['emoji_reactions'],
		);
	}

	public function testRemoteCountsAggregateEveryLocalAccountWhileViewerStateStaysPersonal(): void
	{
		$this->following->insert(new FollowedActor(
			id: 'follow-bob',
			localUserId: 'bob',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		$service = $this->service();
		$service->likeRemote('alice', self::OBJECT);
		$service->reactToRemote('alice', self::OBJECT, '❤');
		$service->likeRemote('bob', self::OBJECT);
		$service->reactToRemote('bob', self::OBJECT, '❤');
		$service->reactToRemote('bob', self::OBJECT, '🎉');

		$alice = $service->remoteInteractionsFor('alice', $this->remotePosts->findPostByObjectId(self::OBJECT));
		$carol = $service->remoteInteractionsFor('carol', $this->remotePosts->findPostByObjectId(self::OBJECT));

		// Two local likes are an observed count of two, not the viewer's 0/1.
		self::assertSame(2, $alice['favourites_count']);
		self::assertSame(0, $alice['reblogs_count']);
		self::assertSame(
			[['emoji' => '❤', 'count' => 2], ['emoji' => '🎉', 'count' => 1]],
			$alice['emoji_reactions'],
		);
		self::assertTrue($alice['viewer']['favourited']);
		self::assertSame(['❤'], $alice['viewer']['reactions']);

		// A viewer without reactions sees the same observed counts but no
		// personal state.
		self::assertSame(2, $carol['favourites_count']);
		self::assertFalse($carol['viewer']['favourited']);
		self::assertSame([], $carol['viewer']['reactions']);
	}

	public function testReportedCountsCarryProvenanceAndFailClosedToNull(): void
	{
		$totals = new InMemoryRemoteEngagementTotalsStore();
		$service = $this->service(engagementTotals: $totals);
		$post = $this->remotePosts->findPostByObjectId(self::OBJECT);
		self::assertNotNull($post);

		// No cached answer: the key is present and explicitly unknown, so a
		// reader never mistakes the observed lower bound for the peer's total.
		$interaction = $service->remoteInteractionsFor('alice', $post);
		self::assertArrayHasKey('reported_counts', $interaction);
		self::assertNull($interaction['reported_counts']);

		$totals->put(new RemoteEngagementTotals(
			objectId: self::OBJECT,
			likes: 12,
			boosts: 4,
			fetchedAt: $this->clock->now(),
		));

		$interaction = $service->remoteInteractionsFor('alice', $post);
		self::assertSame(
			[
				'likes' => 12,
				'boosts' => 4,
				'fetched_at' => Time::format($this->clock->now()),
				'stale' => false,
			],
			$interaction['reported_counts'],
		);
		// The observed integer counts are untouched by the reported answer.
		self::assertSame(0, $interaction['favourites_count']);
	}

	public function testAStaleReportedTotalIsMarkedStale(): void
	{
		$totals = new InMemoryRemoteEngagementTotalsStore();
		$totals->put(new RemoteEngagementTotals(
			objectId: self::OBJECT,
			likes: 3,
			boosts: null,
			fetchedAt: $this->clock->now()->modify(
				'-' . (RemoteEngagementTotalsStore::TTL_SECONDS + 60) . ' seconds',
			),
		));

		$service = $this->service(engagementTotals: $totals);
		$post = $this->remotePosts->findPostByObjectId(self::OBJECT);
		self::assertNotNull($post);

		$interaction = $service->remoteInteractionsFor('alice', $post);
		self::assertNotNull($interaction['reported_counts']);
		self::assertTrue($interaction['reported_counts']['stale']);
		self::assertSame(3, $interaction['reported_counts']['likes']);
	}

	public function testRemoteBoostCountsIncludeStoredRemoteAnnounces(): void
	{
		// Remote actors announcing the same object land as boost rows in the
		// remote store; they are observed engagement the status may report.
		foreach (['carol-remote', 'dave-remote'] as $actor) {
			$this->remotePosts->insert(new RemotePost(
				activityId: 'https://remote.example/activities/announce-' . $actor,
				objectId: self::OBJECT,
				actorId: 'https://' . $actor . '.example/users/' . $actor,
				kind: RemotePostKind::Boost,
				content: '',
				contentWarning: null,
				publishedAt: Time::parse('2026-11-11T10:00:00Z'),
			));
		}
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/announce-deleted',
			objectId: self::OBJECT,
			actorId: 'https://erin.example/users/erin',
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:00:00Z'),
		));
		$this->remotePosts->softDeleteByActivityId(
			'https://remote.example/activities/announce-deleted',
			'https://erin.example/users/erin',
			Time::parse('2026-11-11T11:00:00Z'),
		);

		$service = $this->service();
		$service->boostRemote('alice', self::OBJECT);

		$alice = $service->remoteInteractionsFor('alice', $this->remotePosts->findPostByObjectId(self::OBJECT));
		$carol = $service->remoteInteractionsFor('carol', $this->remotePosts->findPostByObjectId(self::OBJECT));

		// One local boost plus two live remote announces; the tombstoned
		// announce is not counted.
		self::assertSame(3, $alice['reblogs_count']);
		self::assertTrue($alice['viewer']['reblogged']);
		self::assertSame(3, $carol['reblogs_count']);
		self::assertFalse($carol['viewer']['reblogged']);
	}

	public function testAnInvalidOutboundEmojiIsRefused(): void
	{
		$service = $this->service();

		foreach (['', 'nice post', ':blob:', '<b>❤</b>'] as $emoji) {
			try {
				$service->reactToRemote('alice', self::OBJECT, $emoji);
				self::fail('Expected the emoji "' . $emoji . '" to be refused.');
			} catch (ReactionException $exception) {
				self::assertSame('invalid_emoji', $exception->reason);
			}
		}

		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));
	}

	public function testAnUnknownRemotePostCannotBeLiked(): void
	{
		$this->expectException(ReactionException::class);
		$this->expectExceptionMessage('Remote post not found.');

		$this->service()->likeRemote('alice', 'https://remote.example/notes/unknown');
	}

	public function testADeletedRemotePostCannotBeLiked(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-2',
			objectId: 'https://remote.example/notes/deleted',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'Gone',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			deletedAt: Time::parse('2026-11-11T09:30:00Z'),
		));

		$this->expectException(ReactionException::class);

		$this->service()->likeRemote('alice', 'https://remote.example/notes/deleted');
	}

	public function testAPublicPostFromAnUnfollowedActorCanBeLiked(): void
	{
		$service = $this->service(remoteActors: $this->fetcher());
		$this->following->remove('alice', self::ACTOR);

		$interaction = $service->likeRemote('alice', self::OBJECT);

		self::assertTrue($interaction['viewer']['favourited']);
		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame('Like', $jobs[0]->payload['activity']['type']);
		self::assertSame('https://remote.example/users/bob/inbox', $jobs[0]->payload['inbox']);
	}

	public function testAFollowersOnlyPostFromAnUnfollowedActorIsRefused(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-followers',
			objectId: 'https://remote.example/notes/followers',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'Followers only',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:10:00Z'),
			audience: Visibility::Followers,
		));
		$this->following->remove('alice', self::ACTOR);

		try {
			$this->service()->likeRemote('alice', 'https://remote.example/notes/followers');
			self::fail('Expected a followers-only post to be refused.');
		} catch (ReactionException $exception) {
			self::assertSame('remote_post_not_followed', $exception->reason);
		}
	}

	public function testANullAudienceRowIsRefreshedOnceBeforeTheFollowGate(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-legacy',
			objectId: 'https://remote.example/notes/legacy',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'Legacy row without audience',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: null,
		));
		$this->following->remove('alice', self::ACTOR);

		$calls = 0;
		$refresher = new class ($this->remotePosts, $calls) implements RemoteAudienceRefresher {
			public function __construct(
				private readonly InMemoryRemotePostRepository $posts,
				private int $calls = 0,
			) {
			}

			public function refreshAudience(string $objectId): void
			{
				$this->calls++;
				$post = $this->posts->findPostByObjectId($objectId);
				if ($post === null) {
					return;
				}
				$this->posts->upsert(new RemotePost(
					activityId: $post->activityId,
					objectId: $post->objectId,
					actorId: $post->actorId,
					kind: $post->kind,
					content: $post->content,
					contentWarning: $post->contentWarning,
					publishedAt: $post->publishedAt,
					objectAuthorId: $post->objectAuthorId,
					deletedAt: $post->deletedAt,
					updatedAt: $post->updatedAt,
					objectType: $post->objectType,
					metadata: $post->metadata,
					quotedObjectId: $post->quotedObjectId,
					inReplyToId: $post->inReplyToId,
					audience: Visibility::Public,
					replyPolicy: $post->replyPolicy,
					hashtags: $post->hashtags,
				));
			}

			public function callCount(): int
			{
				return $this->calls;
			}
		};

		$service = $this->service(remoteActors: $this->fetcher(), refresher: $refresher);
		$interaction = $service->likeRemote('alice', 'https://remote.example/notes/legacy');

		self::assertTrue($interaction['viewer']['favourited']);
		self::assertSame(1, $refresher->callCount());
	}

	public function testARefresherThatCannotProveAnAudienceKeepsTheRefusal(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-legacy-2',
			objectId: 'https://remote.example/notes/legacy-2',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'Legacy row without audience',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: null,
		));
		$this->following->remove('alice', self::ACTOR);

		$refresher = new class implements RemoteAudienceRefresher {
			public int $calls = 0;

			public function refreshAudience(string $objectId): void
			{
				$this->calls++;
			}
		};

		try {
			$this->service(remoteActors: $this->fetcher(), refresher: $refresher)
				->likeRemote('alice', 'https://remote.example/notes/legacy-2');
			self::fail('Expected a still-unknown audience to be refused.');
		} catch (ReactionException $exception) {
			self::assertSame('remote_post_not_followed', $exception->reason);
		}
		self::assertSame(1, $refresher->calls);
	}

	public function testAPendingFollowerCannotReactToAFollowersOnlyLocalPost(): void
	{
		$post = new \AlohaSocial\Core\Domain\Post\Post(
			id: 'post-followers',
			authorId: 'alice',
			content: 'Only my followers should see this.',
			visibility: Visibility::Followers,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
		);
		$this->posts->insert($post);
		$this->followers->insert(new Follower(
			id: 'follower-pending',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:30:00Z'),
			state: FollowState::Pending,
		));

		$actor = new RemoteActor(
			actorId: self::ACTOR,
			keyId: self::ACTOR . '#main-key',
			inboxUrl: self::INBOX,
			publicKeyPem: 'test-public-key',
		);
		$activity = [
			'id' => 'https://remote.example/activities/like-pending',
			'type' => 'Like',
			'actor' => self::ACTOR,
			'object' => 'https://social.example/api/v1/posts/post-followers',
		];

		try {
			$this->service()->receiveLike($actor, $activity);
			self::fail('A pending follower must not react to a followers-only post.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('not_authorized', $exception->reason);
		}

		self::assertSame(0, $this->reactions->countsForPosts(['post-followers'])['post-followers']['likes']);
		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));

		$this->followers->updateState(
			'follower-pending',
			'alice',
			FollowState::Pending,
			FollowState::Accepted,
		);
		$this->service()->receiveLike($actor, [
			...$activity,
			'id' => 'https://remote.example/activities/like-accepted',
		]);

		self::assertSame(1, $this->reactions->countsForPosts(['post-followers'])['post-followers']['likes']);
	}

	public function testABlockedActorCannotBeLiked(): void
	{
		$this->blocks->insert(new Block('block-1', 'alice', self::ACTOR, Time::parse('2026-11-11T09:00:00Z')));

		try {
			$this->service()->likeRemote('alice', self::OBJECT);
			self::fail('Expected a blocked actor to be refused.');
		} catch (ReactionException $exception) {
			self::assertSame('blocked_actor', $exception->reason);
		}
	}

	public function testAnActorThatBlockedTheLocalAccountCannotReceiveNewReactions(): void
	{
		$inboundBlocks = new InMemoryInboundBlockRepository();
		$inboundBlocks->block('alice', self::ACTOR, 'https://remote.example/activities/block-1');
		$service = $this->service(inboundBlocks: $inboundBlocks);

		foreach ([
			fn () => $service->likeRemote('alice', self::OBJECT),
			fn () => $service->reactToRemote('alice', self::OBJECT, '❤'),
		] as $action) {
			try {
				$action();
				self::fail('Expected a remote actor block to refuse the interaction.');
			} catch (ReactionException $exception) {
				self::assertSame('blocked_actor', $exception->reason);
			}
		}

		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));
	}

	public function testAnInboundBlockLetsTheLocalAccountRemoveAReactionWithoutSendingAnUndo(): void
	{
		$reaction = new Reaction(
			direction: ReactionDirection::Out,
			subjectId: 'alice',
			objectId: self::OBJECT,
			localPostId: null,
			kind: ReactionKind::Like,
			emoji: null,
			iconUrl: null,
			activityId: $this->activities->likeId('alice', self::OBJECT),
			createdAt: Time::parse('2026-11-11T09:30:00Z'),
		);
		$this->reactions->insert($reaction);
		$emojiReaction = new Reaction(
			direction: ReactionDirection::Out,
			subjectId: 'alice',
			objectId: self::OBJECT,
			localPostId: null,
			kind: ReactionKind::Emoji,
			emoji: '❤',
			iconUrl: null,
			activityId: $this->activities->reactionId('alice', self::OBJECT, '❤'),
			createdAt: Time::parse('2026-11-11T09:30:00Z'),
		);
		$this->reactions->insert($emojiReaction);
		$inboundBlocks = new InMemoryInboundBlockRepository();
		$inboundBlocks->block('alice', self::ACTOR, 'https://remote.example/activities/block-1');
		$this->following->remove('alice', self::ACTOR);

		$interaction = $this->service(inboundBlocks: $inboundBlocks)->unlikeRemote('alice', self::OBJECT);
		$emojiInteraction = $this->service(inboundBlocks: $inboundBlocks)->unreactFromRemote('alice', self::OBJECT, '❤');

		self::assertFalse($interaction['viewer']['favourited']);
		self::assertNull($this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null));
		self::assertSame([], $emojiInteraction['viewer']['reactions']);
		self::assertNull($this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Emoji, '❤'));
		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));
	}

	public function testTheLocalLikeSurvivesADeliveryQueueFailure(): void
	{
		$service = $this->service(new RejectingJobQueue());

		try {
			$service->likeRemote('alice', self::OBJECT);
			self::fail('Expected the queue failure to surface.');
		} catch (RuntimeException $exception) {
			self::assertSame('The delivery queue is unavailable.', $exception->getMessage());
		}

		self::assertNotNull(
			$this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null),
			'The local like must not depend on remote delivery.',
		);
	}

	public function testAnUnreachableInboxRefusesTheLikeBeforeAnythingIsStored(): void
	{
		$this->following->remove('alice', self::ACTOR);
		$service = $this->service();

		try {
			$service->likeRemote('alice', self::OBJECT);
			self::fail('Expected the missing inbox to surface.');
		} catch (ReactionException $exception) {
			self::assertSame('remote_delivery_unreachable', $exception->reason);
		}

		self::assertNull(
			$this->reactions->find(ReactionDirection::Out, 'alice', self::OBJECT, ReactionKind::Like, null),
			'A like the peer can never see must not be stored.',
		);
		self::assertSame([], $this->queue->reserve(10, $this->clock->now()));
	}

	public function testTheInboxResolverDeliversWithoutAFullActorFetch(): void
	{
		$this->following->remove('alice', self::ACTOR);
		$service = $this->service(actorInboxes: new class ('https://remote.example/users/bob', 'https://remote.example/users/bob/inbox') implements ActorInboxResolver {
			public function __construct(
				private readonly string $actorId,
				private readonly string $inboxUrl,
			) {
			}

			public function inboxFor(string $actorId): ?string
			{
				return $actorId === $this->actorId ? $this->inboxUrl : null;
			}
		});

		$service->likeRemote('alice', self::OBJECT);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame(self::INBOX, $jobs[0]->payload['inbox']);
	}

	public function testEachLikeLifecycleGetsItsOwnActivityId(): void
	{
		$service = $this->service();

		$service->likeRemote('alice', self::OBJECT);
		$firstLikeId = $this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		)?->activityId;

		$service->unlikeRemote('alice', self::OBJECT);
		$this->clock->advance(1);
		$service->likeRemote('alice', self::OBJECT);
		$secondLikeId = $this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Like,
			null,
		)?->activityId;

		self::assertNotNull($firstLikeId);
		self::assertNotNull($secondLikeId);
		// The whole point: the receiver's replay log must see two different
		// activities, not one id it already accepted.
		self::assertNotSame($firstLikeId, $secondLikeId);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(3, $jobs);

		$likeActivities = [];
		foreach ($jobs as $job) {
			$activity = $job->payload['activity'];
			$likeActivities[] = $activity['type'] === 'Like' ? $activity['id'] : $activity['object']['id'];
		}

		self::assertSame([$firstLikeId, $firstLikeId, $secondLikeId], $likeActivities);
	}

	public function testEachEmojiReactLifecycleGetsItsOwnActivityId(): void
	{
		$service = $this->service();

		$service->reactToRemote('alice', self::OBJECT, '❤');
		$firstId = $this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Emoji,
			'❤',
		)?->activityId;

		$service->unreactFromRemote('alice', self::OBJECT, '❤');
		$this->clock->advance(1);
		$service->reactToRemote('alice', self::OBJECT, '❤');
		$secondId = $this->reactions->find(
			ReactionDirection::Out,
			'alice',
			self::OBJECT,
			ReactionKind::Emoji,
			'❤',
		)?->activityId;

		self::assertNotNull($firstId);
		self::assertNotNull($secondId);
		self::assertNotSame($firstId, $secondId);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(3, $jobs);

		$ids = [];
		foreach ($jobs as $job) {
			$activity = $job->payload['activity'];
			$ids[] = $activity['type'] === 'EmojiReact' ? $activity['id'] : $activity['object']['id'];
		}

		self::assertSame([$firstId, $firstId, $secondId], $ids);
	}

	public function testAPublicRemotePostReadDoesNotNeedAFollow(): void
	{
		$this->following->remove('alice', self::ACTOR);

		$post = $this->service()->remotePostFor('alice', self::OBJECT);

		self::assertSame(self::OBJECT, $post->objectId);
	}

	public function testAFollowersOnlyRemotePostReadNeedsAnAcceptedFollow(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-followers',
			objectId: 'https://remote.example/notes/followers',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'Followers only',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:10:00Z'),
			audience: Visibility::Followers,
		));
		$this->following->remove('alice', self::ACTOR);
		$this->following->insert(new FollowedActor(
			id: 'follow-2',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
			state: \AlohaSocial\Core\Domain\Federation\FollowState::Pending,
		));

		try {
			$this->service()->remotePostFor('alice', 'https://remote.example/notes/followers');
			self::fail('Expected a followers-only post to require an accepted follow.');
		} catch (ReactionException $exception) {
			self::assertSame('remote_post_not_followed', $exception->reason);
		}
	}

	private function service(
		?JobQueue $queue = null,
		?InMemoryInboundBlockRepository $inboundBlocks = null,
		?RemoteActorFetcher $remoteActors = null,
		?ActorInboxResolver $actorInboxes = null,
		?RemoteEngagementTotalsStore $engagementTotals = null,
		?ModerationPolicy $moderation = null,
		?RemoteAudienceRefresher $refresher = null,
	): ReactionService
	{
		return new ReactionService(
			posts: $this->posts,
			favourites: new InMemoryFavouriteRepository(),
			reactions: $this->reactions,
			followers: $this->followers,
			following: $this->following,
			blocks: $this->blocks,
			activities: $this->activities,
			queue: $queue ?? $this->queue,
			clock: $this->clock,
			mutes: new InMemoryMuteRepository(),
			remotePosts: $this->remotePosts,
			inboundBlocks: $inboundBlocks,
			remoteActors: $remoteActors,
			actorInboxes: $actorInboxes,
			engagementTotals: $engagementTotals,
			moderation: $moderation,
			remoteAudienceRefresher: $refresher,
		);
	}

	private function fetcher(): RemoteActorFetcher
	{
		return new class implements RemoteActorFetcher {
			public function fetch(string $actorId): RemoteActor
			{
				return new RemoteActor(
					actorId: $actorId,
					keyId: $actorId . '#main-key',
					inboxUrl: 'https://remote.example/users/bob/inbox',
					publicKeyPem: 'test-public-key',
				);
			}
		};
	}

	private function seedFollow(): void
	{
		$this->following->insert(new FollowedActor(
			id: 'follow-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	private function seedRemotePost(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'A remote post',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: Visibility::Public,
		));
	}
}
