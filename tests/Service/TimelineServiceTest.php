<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\InMemoryHomeTimelineRepository;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimelineServiceTest extends TestCase
{
	private InMemoryPostRepository $repository;

	private InMemoryFollowingRepository $following;

	private InMemoryRemotePostRepository $remotePosts;

	private TimelineService $timelines;

	protected function setUp(): void
	{
		$this->repository = new InMemoryPostRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->timelines = new TimelineService(
			$this->repository,
			new InMemoryHomeTimelineRepository(
				$this->repository,
				$this->remotePosts,
				$this->following,
				new InMemoryBlockRepository(),
			),
		);
	}

	#[DataProvider('limits')]
	public function testClampsTheLimit(int $requested, int $expected): void
	{
		self::assertSame($expected, $this->timelines->clamp($requested));
	}

	/**
	 * @return iterable<string, array{int, int}>
	 */
	public static function limits(): iterable
	{
		yield 'zero' => [0, 1];
		yield 'negative' => [-5, 1];
		yield 'normal' => [20, 20];
		yield 'at the ceiling' => [TimelineService::MAX_LIMIT, TimelineService::MAX_LIMIT];
		yield 'above the ceiling' => [500, TimelineService::MAX_LIMIT];
	}

	public function testRejectsAnUnparseableCursor(): void
	{
		$this->expectException(InvalidCursorException::class);

		$this->timelines->public(20, 'yesterday');
	}

	public function testCursorIsExclusive(): void
	{
		$this->repository->insert($this->post('old', '2026-11-11T10:00:00Z'));
		$this->repository->insert($this->post('new', '2026-11-11T10:05:00Z'));

		$page = $this->timelines->public(20, '2026-11-11T10:05:00Z');

		self::assertSame(['old'], array_map(static fn (Post $post): string => $post->id, $page));
	}

	public function testSignedInPublicTimelineCanHideRepliesBeforePaging(): void
	{
		$this->repository->insert($this->post('root', '2026-11-11T10:02:00Z'));
		$this->repository->insert(new Post(
			'reply',
			'alice',
			'reply',
			Visibility::Public,
			Time::parse('2026-11-11T10:03:00Z'),
			inReplyToId: 'root',
		));

		$posts = $this->timelines->public(1, hideReplies: true);

		self::assertSame(['root'], array_map(static fn (Post $post): string => $post->id, $posts));
	}

	public function testPublicSurfacesHideDomainsOnlyForTheSignedInReader(): void
	{
		$hiddenDomains = new InMemoryHiddenDomainRepository();
		$hiddenDomains->save(new HiddenDomain('bob', 'blocked.example', Time::parse('2026-11-11T09:00:00Z')));
		$timelines = new TimelineService(
			$this->repository,
			new InMemoryHomeTimelineRepository(
				$this->repository,
				$this->remotePosts,
				$this->following,
				new InMemoryBlockRepository(),
			),
			hiddenDomains: $hiddenDomains,
		);
		$tagged = static fn (string $id, string $at, string $author): Post => new Post(
			$id,
			$author,
			'hello #news',
			Visibility::Public,
			Time::parse($at),
		);
		$this->repository->insert($tagged('remote', '2026-11-11T10:03:00Z', 'https://blocked.example/users/carol'));
		$this->repository->insert($tagged('fine', '2026-11-11T10:02:00Z', 'https://fine.example/users/dave'));
		$this->repository->insert($tagged('local', '2026-11-11T10:01:00Z', 'alice'));

		$ids = static fn (array $posts): array => array_map(static fn (Post $post): string => $post->id, $posts);

		self::assertSame(['fine', 'local'], $ids($timelines->public(20, viewerId: 'bob')));
		self::assertSame(['remote', 'fine', 'local'], $ids($timelines->public(20)));
		self::assertSame(['fine', 'local'], $ids($timelines->tag('news', 20, viewerId: 'bob')));
		self::assertSame(['fine', 'local'], $ids($timelines->followedTags(['news'], 20, viewerId: 'bob')));
	}

	public function testCursorIdKeepsTheRestOfTheSecond(): void
	{
		$this->repository->insert($this->post('aaa', '2026-11-11T10:05:00Z'));
		$this->repository->insert($this->post('bbb', '2026-11-11T10:05:00Z'));
		$this->repository->insert($this->post('ccc', '2026-11-11T10:05:00Z'));

		$page = $this->timelines->public(20, '2026-11-11T10:05:00Z', 'ccc');

		self::assertSame(['bbb', 'aaa'], array_map(static fn (Post $post): string => $post->id, $page));
	}

	public function testCursorIdWithoutATimestampIsRejected(): void
	{
		$this->expectException(InvalidCursorException::class);

		$this->timelines->public(20, null, 'post-id');
	}

	public function testAnEmptyCursorMeansTheFirstPage(): void
	{
		$this->repository->insert($this->post('p1', '2026-11-11T10:00:00Z'));

		self::assertCount(1, $this->timelines->public(20, '   '));
	}

	public function testHomeTimelineShowsOwnPostsAndNotUnfollowedPublicOnes(): void
	{
		$this->repository->insert($this->post('own-private', '2026-11-11T10:00:00Z', 'alice', Visibility::Followers));
		$this->repository->insert($this->post('other-private', '2026-11-11T10:01:00Z', 'bob', Visibility::Followers));
		$this->repository->insert($this->post('other-public', '2026-11-11T10:02:00Z', 'bob', Visibility::Public));

		$ids = array_map(static fn (object $entry): string => $entry->id, $this->timelines->home('alice'));

		self::assertSame(['own-private'], $ids);
	}

	public function testHomeTimelineFillsPastRepeatedBoostsBeforeReturningAPage(): void
	{
		$actor = 'https://remote.example/users/booster';
		$this->following->insert(new FollowedActor(
			'follow-booster', 'alice', $actor, 'https://remote.example/inbox',
			Time::parse('2026-11-11T09:00:00Z'), FollowState::Accepted,
		));
		for ($index = 0; $index < 30; ++$index) {
			$minute = 30 - $index;
			$this->remotePosts->insert(new RemotePost(
				'boost-' . str_pad((string) $index, 2, '0', STR_PAD_LEFT),
				'https://remote.example/objects/shared',
				$actor,
				RemotePostKind::Boost,
				'shared content',
				null,
				Time::parse(sprintf('2026-11-11T10:%02d:00Z', $minute)),
				'https://remote.example/users/original-author',
			));
		}
		for ($index = 0; $index < 10; ++$index) {
			$this->repository->insert($this->post(
				'own-' . $index,
				sprintf('2026-11-11T09:%02d:00Z', 50 - $index),
			));
		}

		$entries = $this->timelines->home('alice', 5);

		self::assertCount(5, $entries);
		self::assertSame('boost-00', $entries[0]->id);
		self::assertSame(['own-0', 'own-1', 'own-2', 'own-3'], array_map(
			static fn ($entry): string => $entry->id,
			array_slice($entries, 1),
		));
	}

	private function post(
		string $id,
		string $publishedAt,
		string $author = 'alice',
		Visibility $visibility = Visibility::Public,
	): Post {
		return new Post($id, $author, 'content', $visibility, Time::parse($publishedAt));
	}
}
