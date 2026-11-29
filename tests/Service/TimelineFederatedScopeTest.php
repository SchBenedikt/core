<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\InMemoryHomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\TimelineScope;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The `scope` parameter on the public, hashtag and followed-tag timelines.
 *
 * The federated scopes read only rows federation already imported — a
 * timeline request never contacts a peer — and every remote row still has
 * to pass the fail-closed corpus rule plus the reader's own blocks, mutes,
 * moderation and domain hides before it is shown.
 */
final class TimelineFederatedScopeTest extends TestCase
{
	private InMemoryPostRepository $posts;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryFollowingRepository $following;

	private InMemoryBlockRepository $blocks;

	private MuteService $mutes;

	private TimelineService $timelines;

	protected function setUp(): void
	{
		$this->posts = new InMemoryPostRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->mutes = new MuteService(
			new InMemoryMuteRepository(),
			new FrozenClock(Time::parse('2026-11-11T12:00:00Z')),
		);
		$this->timelines = new TimelineService(
			$this->posts,
			new InMemoryHomeTimelineRepository(
				$this->posts,
				$this->remotePosts,
				$this->following,
				$this->blocks,
			),
			remotePosts: $this->remotePosts,
			remoteAccess: new RemotePostAccess(
				$this->following,
				$this->blocks,
				new InMemoryInboundBlockRepository(),
			),
			mutes: $this->mutes,
		);
	}

	public function testTheDefaultScopeIsLocalOnly(): void
	{
		$this->posts->insert($this->localPost('local-1', '2026-11-11T10:02:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:03:00Z'));

		$rows = $this->timelines->public(20);

		self::assertSame(['local-1'], array_map(
			static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId,
			$rows,
		));
	}

	public function testTheFederatedScopeListsOnlyImportedPublicRemotePosts(): void
	{
		$this->posts->insert($this->localPost('local-1', '2026-11-11T10:02:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:03:00Z'));
		$this->remotePosts->insert($this->remotePost(
			'https://peer.example/activities/2',
			'2026-11-11T10:01:00Z',
			audience: Visibility::Followers,
		));
		$this->remotePosts->insert($this->remotePost(
			'https://peer.example/activities/3',
			'2026-11-11T10:00:00Z',
			audience: null,
		));
		$this->remotePosts->insert(new RemotePost(
			'https://peer.example/activities/4',
			'https://peer.example/objects/4',
			'https://peer.example/users/bob',
			RemotePostKind::Boost,
			'',
			null,
			Time::parse('2026-11-11T10:04:00Z'),
			audience: Visibility::Public,
		));

		$rows = $this->timelines->public(20, scope: TimelineScope::Federated);

		self::assertSame(
			['https://peer.example/activities/1'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $rows),
		);
	}

	public function testTheAllScopeMergesLocalAndRemoteRowsInOneOrder(): void
	{
		$this->posts->insert($this->localPost('local-old', '2026-11-11T10:01:00Z'));
		$this->posts->insert($this->localPost('local-new', '2026-11-11T10:04:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:03:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/2', '2026-11-11T10:02:00Z'));

		$rows = $this->timelines->public(20, scope: TimelineScope::All);

		self::assertSame(
			['local-new', 'https://peer.example/activities/1', 'https://peer.example/activities/2', 'local-old'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $rows),
		);
	}

	public function testTheMergedCursorContinuesAcrossBothStores(): void
	{
		$this->posts->insert($this->localPost('local-1', '2026-11-11T10:05:00Z'));
		$this->posts->insert($this->localPost('local-2', '2026-11-11T10:01:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:04:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/2', '2026-11-11T10:02:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/3', '2026-11-11T10:00:00Z'));

		$first = $this->timelines->public(2, scope: TimelineScope::All);
		self::assertSame(
			['local-1', 'https://peer.example/activities/1'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $first),
		);

		$last = $first[array_key_last($first)];
		$second = $this->timelines->public(
			2,
			before: Time::format($last->publishedAt),
			beforeId: $last instanceof Post ? $last->id : $last->activityId,
			scope: TimelineScope::All,
		);

		self::assertSame(
			['https://peer.example/activities/2', 'local-2'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $second),
		);

		$last = $second[array_key_last($second)];
		$third = $this->timelines->public(
			2,
			before: Time::format($last->publishedAt),
			beforeId: $last instanceof Post ? $last->id : $last->activityId,
			scope: TimelineScope::All,
		);

		self::assertSame(
			['https://peer.example/activities/3'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $third),
		);
	}

	public function testTheHashtagScopeMergesBothStoresOnTheSameTag(): void
	{
		$this->posts->insert(new Post(
			'local-1',
			'alice',
			'local #news',
			Visibility::Public,
			Time::parse('2026-11-11T10:02:00Z'),
		));
		$this->remotePosts->insert($this->remotePost(
			'https://peer.example/activities/1',
			'2026-11-11T10:03:00Z',
			hashtags: ['news'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://peer.example/activities/2',
			'2026-11-11T10:01:00Z',
			hashtags: ['tech'],
		));

		$rows = $this->timelines->tag('news', 20, scope: TimelineScope::All);

		self::assertSame(
			['https://peer.example/activities/1', 'local-1'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $rows),
		);

		$federated = $this->timelines->tag('news', 20, scope: TimelineScope::Federated);
		self::assertSame(
			['https://peer.example/activities/1'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $federated),
		);
	}

	public function testTheFollowedTagsScopeIncludesRemotePostsOnFollowedTags(): void
	{
		$this->posts->insert(new Post(
			'local-1',
			'alice',
			'local #devops',
			Visibility::Public,
			Time::parse('2026-11-11T10:01:00Z'),
		));
		$this->remotePosts->insert($this->remotePost(
			'https://peer.example/activities/1',
			'2026-11-11T10:03:00Z',
			hashtags: ['devops'],
		));
		$this->remotePosts->insert($this->remotePost(
			'https://peer.example/activities/2',
			'2026-11-11T10:02:00Z',
			hashtags: ['news'],
		));

		$rows = $this->timelines->followedTags(['devops'], 20, scope: TimelineScope::All);

		self::assertSame(
			['https://peer.example/activities/1', 'local-1'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $rows),
		);
	}

	public function testAHiddenReplyStaysHiddenInTheFederatedScope(): void
	{
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/root', '2026-11-11T10:03:00Z'));
		$this->remotePosts->insert(new RemotePost(
			'https://peer.example/activities/reply',
			'https://peer.example/objects/reply',
			'https://peer.example/users/bob',
			RemotePostKind::Post,
			'a reply',
			null,
			Time::parse('2026-11-11T10:04:00Z'),
			audience: Visibility::Public,
			inReplyToId: 'https://peer.example/objects/root',
		));

		$rows = $this->timelines->public(20, hideReplies: true, scope: TimelineScope::Federated);

		self::assertSame(
			['https://peer.example/activities/root'],
			array_map(static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId, $rows),
		);
	}

	public function testAReaderBlockHidesTheRemoteActorForThatReaderOnly(): void
	{
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:03:00Z'));
		$this->blocks->insert(new Block(
			'block-1',
			'alice',
			'https://peer.example/users/bob',
			Time::parse('2026-11-11T09:00:00Z'),
		));

		$blocked = $this->timelines->public(20, viewerId: 'alice', scope: TimelineScope::Federated);
		$other = $this->timelines->public(20, viewerId: 'carol', scope: TimelineScope::Federated);
		$anonymous = $this->timelines->public(20, scope: TimelineScope::Federated);

		self::assertSame([], $blocked);
		self::assertSame(['https://peer.example/activities/1'], array_map(
			static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId,
			$other,
		));
		self::assertSame(['https://peer.example/activities/1'], array_map(
			static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId,
			$anonymous,
		));
	}

	public function testAMutedRemoteActorIsHiddenFromTheMergingReader(): void
	{
		$this->posts->insert($this->localPost('local-1', '2026-11-11T10:01:00Z'));
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:03:00Z'));
		$this->mutes->mute('alice', 'https://peer.example/users/bob');

		$rows = $this->timelines->public(20, viewerId: 'alice', scope: TimelineScope::All);

		self::assertSame(['local-1'], array_map(
			static fn ($post): string => $post instanceof Post ? $post->id : $post->activityId,
			$rows,
		));

		$unmuted = $this->timelines->public(20, viewerId: 'carol', scope: TimelineScope::All);
		self::assertCount(2, $unmuted);
	}

	public function testAFederatedScopeWithoutARemoteStoreIsEmpty(): void
	{
		$this->posts->insert($this->localPost('local-1', '2026-11-11T10:01:00Z'));
		$timelines = new TimelineService(
			$this->posts,
			new InMemoryHomeTimelineRepository(
				$this->posts,
				new InMemoryRemotePostRepository(),
				$this->following,
				$this->blocks,
			),
		);

		self::assertSame([], $timelines->public(20, scope: TimelineScope::Federated));
		self::assertSame(['local-1'], array_map(
			static fn (Post $post): string => $post->id,
			$timelines->public(20, scope: TimelineScope::All),
		));
	}

	public function testAMediaFilterExcludesRemoteRows(): void
	{
		$this->remotePosts->insert($this->remotePost('https://peer.example/activities/1', '2026-11-11T10:03:00Z'));

		self::assertSame(
			[],
			$this->timelines->public(
				20,
				scope: TimelineScope::Federated,
				mediaKind: \AlohaSocial\Core\Domain\Media\MediaKind::Image,
			),
		);
	}

	private function localPost(string $id, string $publishedAt): Post
	{
		return new Post($id, 'alice', 'local content', Visibility::Public, Time::parse($publishedAt));
	}

	private function remotePost(
		string $activityId,
		string $publishedAt,
		?Visibility $audience = Visibility::Public,
		array $hashtags = [],
	): RemotePost {
		return new RemotePost(
			$activityId,
			'https://peer.example/objects/' . $activityId,
			'https://peer.example/users/bob',
			RemotePostKind::Post,
			'remote content',
			null,
			Time::parse($publishedAt),
			'https://peer.example/users/bob',
			audience: $audience,
			hashtags: $hashtags,
		);
	}
}
