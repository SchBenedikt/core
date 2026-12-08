<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\EmptyInboxResolver;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_values;

/**
 * Like and reply delivery must agree on the parent author's inbox.
 *
 * Both paths resolve the inbox live (resolver, then actor fetch); a stored
 * follow edge is only a fallback when no live source answers. A follow
 * recorded before the peer moved its inbox must never win over the fresh
 * address — otherwise the Like lands in a dead inbox while the reply
 * reaches the new one.
 *
 * Refs #175.
 */
final class RemoteReactionReplyParityTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const OLD_INBOX = 'https://remote.example/users/bob/inbox-old';

	private const NEW_INBOX = 'https://remote.example/users/bob/inbox-new';

	private const OBJECT = 'https://remote.example/notes/9';

	private FrozenClock $clock;

	private InMemoryPostRepository $posts;

	private InMemoryJobQueue $queue;

	private InMemoryFollowingRepository $following;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryBlockRepository $blocks;

	private ActivityFactory $activities;

	private ArrayConfig $postConfig;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->posts = new InMemoryPostRepository();
		$this->queue = new InMemoryJobQueue($this->clock, new RandomIdGenerator());
		$this->following = new InMemoryFollowingRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->activities = new ActivityFactory(new ArrayConfig([InstanceInfo::CONFIG_APP => [
			'instance.url' => 'https://social.example',
		]]));
		$this->postConfig = new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]);

		// The follow edge still carries the inbox the peer used before it
		// moved; the live sources already know the new one.
		$this->following->insert(new FollowedActor(
			id: 'follow-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: self::OLD_INBOX,
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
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

	public function testLikeAndReplyUseTheSameFreshParentInboxAfterAnInboxChange(): void
	{
		$this->reactionService()->likeRemote('alice', self::OBJECT);

		$deliveries = $this->deliveries();
		self::assertCount(1, $deliveries);
		self::assertSame('Like', $deliveries[0]->payload['activity']['type']);
		self::assertSame(self::NEW_INBOX, $deliveries[0]->payload['inbox']);

		$this->postService()->create(new CreatePost('alice', 'hi', inReplyToId: self::OBJECT));

		$deliveries = $this->deliveries();
		self::assertCount(2, $deliveries);
		$inboxes = [];
		foreach ($deliveries as $job) {
			$inboxes[] = $job->payload['inbox'];
		}
		self::assertSame([self::NEW_INBOX, self::NEW_INBOX], $inboxes);

		// pending() orders by (availableAt, id), not by creation order, so
		// the reply is found by activity type instead of by index.
		$replies = array_values(array_filter(
			$deliveries,
			static fn (Job $job): bool => ($job->payload['activity']['type'] ?? null) === 'Create',
		));
		self::assertCount(1, $replies);
		self::assertSame(self::OBJECT, $replies[0]->payload['activity']['object']['inReplyTo']);
	}

	/** @return list<Job> */
	private function deliveries(): array
	{
		return array_values(array_filter(
			$this->queue->pending(),
			static fn (Job $job): bool => $job->type === JobType::FEDERATION_DELIVER,
		));
	}

	private function reactionService(): ReactionService
	{
		return new ReactionService(
			posts: $this->posts,
			favourites: new InMemoryFavouriteRepository(),
			reactions: new InMemoryReactionRepository(),
			followers: new InMemoryFollowerRepository(),
			following: $this->following,
			blocks: $this->blocks,
			activities: $this->activities,
			queue: $this->queue,
			clock: $this->clock,
			mutes: new InMemoryMuteRepository(),
			remotePosts: $this->remotePosts,
			remoteActors: $this->fetcher(),
			actorInboxes: $this->resolver(),
		);
	}

	private function postService(): PostService
	{
		return new PostService(
			$this->posts,
			new InMemoryAttachmentRepository(),
			$this->queue,
			new EmptyInboxResolver(),
			new ActivityFactory($this->postConfig),
			$this->clock,
			new SequenceIdGenerator('post-'),
			remotePosts: $this->remotePosts,
			remoteAccess: new RemotePostAccess($this->following, $this->blocks),
			remoteActors: $this->fetcher(),
			actorInboxes: $this->resolver(),
		);
	}

	private function resolver(): ActorInboxResolver
	{
		return new class implements ActorInboxResolver {
			public function inboxFor(string $actorId): ?string
			{
				return $actorId === 'https://remote.example/users/bob'
					? 'https://remote.example/users/bob/inbox-new'
					: null;
			}
		};
	}

	private function fetcher(): RemoteActorFetcher
	{
		return new class implements RemoteActorFetcher {
			public function fetch(string $actorId): RemoteActor
			{
				return new RemoteActor(
					actorId: $actorId,
					keyId: $actorId . '#main-key',
					inboxUrl: 'https://remote.example/users/bob/inbox-new',
					publicKeyPem: 'test-public-key',
				);
			}
		};
	}
}
