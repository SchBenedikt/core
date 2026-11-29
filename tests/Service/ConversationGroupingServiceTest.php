<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteThreadRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemoteThreadPost;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\ConversationGroup;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\ConversationGroupingService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * Conversation grouping over one feed page.
 *
 * The service reads only stored rows: local posts, delivered remote posts
 * and the fetched thread cache. These tests pin the grouping contract —
 * verified roots, neutral placeholders for missing or restricted parents,
 * bounded depth, cycle safety, boost-of-reply membership and the collapse
 * bound — without any remote fetch.
 */
final class ConversationGroupingServiceTest extends TestCase
{
	private const VIEWER = 'alice';

	private const BOB = 'https://remote.example/users/bob';

	private const BASE = 'https://social.example';

	private InMemoryPostRepository $posts;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryRemoteThreadRepository $threads;

	private ConversationGroupingService $grouping;

	protected function setUp(): void
	{
		$this->posts = new InMemoryPostRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->threads = new InMemoryRemoteThreadRepository();
		$this->grouping = new ConversationGroupingService(
			$this->posts,
			$this->remotePosts,
			$this->threads,
			new RemotePostAccess(
				new InMemoryFollowingRepository(),
				new InMemoryBlockRepository(),
				new InMemoryInboundBlockRepository(),
			),
			new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => self::BASE],
			])),
		);
	}

	public function testRepliesGroupUnderTheVerifiedRootWithContextAndParticipants(): void
	{
		$this->posts->insert($this->post('root', 'bob', 'root post', '2026-11-11T10:00:00Z'));
		$this->posts->insert($this->post('reply-1', 'carol', 'first reply', '2026-11-11T10:01:00Z', inReplyToId: 'root'));
		$this->posts->insert($this->post('reply-2', 'dave', 'second reply', '2026-11-11T10:02:00Z', inReplyToId: 'root'));
		$this->posts->insert($this->post('other', 'erin', 'unrelated', '2026-11-11T10:03:00Z'));

		$items = $this->grouping->group([
			$this->entry('reply-2', 'dave', 'second reply', '2026-11-11T10:02:00Z', inReplyToId: 'root'),
			$this->entry('other', 'erin', 'unrelated', '2026-11-11T10:03:00Z'),
			$this->entry('reply-1', 'carol', 'first reply', '2026-11-11T10:01:00Z', inReplyToId: 'root'),
			$this->entry('root', 'bob', 'root post', '2026-11-11T10:00:00Z'),
		], self::VIEWER);

		self::assertCount(3, $items);
		// Page order is preserved: the newest member anchors the conversation,
		// the older member collapses into it and unrelated entries pass through.
		self::assertSame('reply-2', $items[0]['entry']->id);
		self::assertSame('other', $items[1]['entry']->id);
		self::assertNull($items[1]['conversation']);
		self::assertSame('root', $items[2]['entry']->id);
		self::assertNull($items[2]['conversation']);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('root', $group->rootRef);
		self::assertTrue($group->rootVerified);
		self::assertSame('root post', $group->root?->content);
		self::assertSame('bob', $group->root?->authorId);
		self::assertSame(['carol', 'dave', 'bob'], $group->participants);
		self::assertSame(['reply-1'], array_map(
			static fn ($member): string => $member->id,
			$group->members,
		));
		self::assertSame(0, $group->collapsedCount);
	}

	public function testNestedRepliesResolveToTheSameVerifiedRoot(): void
	{
		$this->posts->insert($this->post('root', 'bob', 'root', '2026-11-11T10:00:00Z'));
		$this->posts->insert($this->post('mid', 'carol', 'middle', '2026-11-11T10:01:00Z', inReplyToId: 'root'));
		$this->posts->insert($this->post('leaf', 'dave', 'leaf', '2026-11-11T10:02:00Z', inReplyToId: 'mid'));

		$items = $this->grouping->group([
			$this->entry('leaf', 'dave', 'leaf', '2026-11-11T10:02:00Z', inReplyToId: 'mid'),
			$this->entry('mid', 'carol', 'middle', '2026-11-11T10:01:00Z', inReplyToId: 'root'),
		], self::VIEWER);

		// Neither reply is the root, so the newest member anchors the group.
		self::assertCount(1, $items);
		self::assertSame('leaf', $items[0]['entry']->id);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('root', $group->rootRef);
		self::assertTrue($group->rootVerified);
		self::assertSame('root', $group->root?->ref);
		self::assertSame(['mid'], array_map(
			static fn ($member): string => $member->id,
			$group->members,
		));
	}

	public function testMissingAndDeletedParentsBecomeNeutralPlaceholders(): void
	{
		$this->posts->insert($this->post('dead', 'bob', 'deleted', '2026-11-11T10:00:00Z'));
		$this->posts->softDelete('dead', Time::parse('2026-11-11T11:00:00Z'));
		$this->posts->insert($this->post('reply-dead', 'carol', 'to deleted', '2026-11-11T10:01:00Z', inReplyToId: 'dead'));
		$this->posts->insert($this->post('reply-missing', 'dave', 'to missing', '2026-11-11T10:02:00Z', inReplyToId: 'never-stored'));

		$items = $this->grouping->group([
			$this->entry('reply-missing', 'dave', 'to missing', '2026-11-11T10:02:00Z', inReplyToId: 'never-stored'),
			$this->entry('reply-dead', 'carol', 'to deleted', '2026-11-11T10:01:00Z', inReplyToId: 'dead'),
		], self::VIEWER);

		self::assertCount(2, $items);
		// items[0] is the newer reply to the never-stored parent; items[1]
		// replies to the deleted root, which verifies but stays hidden.
		$missing = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $missing);
		self::assertFalse($missing->rootVerified);
		self::assertNull($missing->root);

		$deleted = $items[1]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $deleted);
		self::assertTrue($deleted->rootVerified);
		self::assertNull($deleted->root);
	}

	public function testARestoredParentKeepsTheChainButStaysHidden(): void
	{
		// A followers-only parent is not readable by this viewer (no
		// relationship service is wired), so the group shows a placeholder
		// while still resolving through it to the public root.
		$this->posts->insert($this->post('root', 'bob', 'public root', '2026-11-11T10:00:00Z'));
		$this->posts->insert(new Post(
			'private-mid', 'carol', 'followers only', Visibility::Followers,
			Time::parse('2026-11-11T10:01:00Z'), inReplyToId: 'root',
		));
		$this->posts->insert($this->post('leaf', 'dave', 'leaf', '2026-11-11T10:02:00Z', inReplyToId: 'private-mid'));

		$items = $this->grouping->group([
			$this->entry('leaf', 'dave', 'leaf', '2026-11-11T10:02:00Z', inReplyToId: 'private-mid'),
		], 'mallory');

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('root', $group->rootRef);
		self::assertTrue($group->rootVerified);
		self::assertSame('public root', $group->root?->content);
	}

	public function testAFollowersOnlyRootIsAPlaceholderForOtherViewers(): void
	{
		$this->posts->insert(new Post(
			'private-root', 'bob', 'members only', Visibility::Followers,
			Time::parse('2026-11-11T10:00:00Z'),
		));
		$this->posts->insert($this->post('reply', 'carol', 'reply', '2026-11-11T10:01:00Z', inReplyToId: 'private-root'));

		$items = $this->grouping->group([
			$this->entry('reply', 'carol', 'reply', '2026-11-11T10:01:00Z', inReplyToId: 'private-root'),
		], 'mallory');

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('private-root', $group->rootRef);
		self::assertTrue($group->rootVerified);
		self::assertNull($group->root);
	}

	public function testTheAuthorStillSeesTheirOwnRestrictedParent(): void
	{
		$this->posts->insert(new Post(
			'private-root', 'bob', 'members only', Visibility::Followers,
			Time::parse('2026-11-11T10:00:00Z'),
		));
		$this->posts->insert($this->post('reply', 'bob', 'own reply', '2026-11-11T10:01:00Z', inReplyToId: 'private-root'));

		$items = $this->grouping->group([
			$this->entry('reply', 'bob', 'own reply', '2026-11-11T10:01:00Z', inReplyToId: 'private-root'),
		], 'bob');

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('members only', $group->root?->content);
	}

	public function testRemoteRepliesGroupWithDeliveredRemoteContext(): void
	{
		$this->remotePosts->insert(new RemotePost(
			'act-root', 'https://remote.example/notes/1', self::BOB, RemotePostKind::Post,
			'remote root', null, Time::parse('2026-11-11T10:00:00Z'),
			audience: Visibility::Public,
		));
		$this->remotePosts->insert(new RemotePost(
			'act-reply', 'https://remote.example/notes/2', self::BOB, RemotePostKind::Post,
			'remote reply', null, Time::parse('2026-11-11T10:01:00Z'),
			inReplyToId: 'https://remote.example/notes/1',
			audience: Visibility::Public,
		));

		$items = $this->grouping->group([
			$this->remoteEntry('act-reply', 'https://remote.example/notes/2', 'remote reply', '2026-11-11T10:01:00Z', inReplyToId: 'https://remote.example/notes/1'),
			$this->remoteEntry('act-root', 'https://remote.example/notes/1', 'remote root', '2026-11-11T10:00:00Z'),
		], self::VIEWER);

		self::assertCount(2, $items);
		self::assertSame('act-reply', $items[0]['entry']->id);
		self::assertSame('act-root', $items[1]['entry']->id);
		self::assertNull($items[1]['conversation']);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('https://remote.example/notes/1', $group->rootRef);
		self::assertTrue($group->rootVerified);
		self::assertSame('remote root', $group->root?->content);
		self::assertSame('remote', $group->root?->kind);
	}

	public function testFetchedThreadContextResolvesAnUndeliveredParent(): void
	{
		$this->threads->upsert(new RemoteThreadPost(
			objectId: 'https://remote.example/notes/ancestor',
			authorId: self::BOB,
			content: 'fetched ancestor',
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			fetchedAt: Time::parse('2026-11-11T10:30:00Z'),
			audience: Visibility::Public,
		));
		$this->remotePosts->insert(new RemotePost(
			'act-reply', 'https://remote.example/notes/9', self::BOB, RemotePostKind::Post,
			'deep reply', null, Time::parse('2026-11-11T10:01:00Z'),
			inReplyToId: 'https://remote.example/notes/missing-mid',
		));
		// The missing middle is itself a thread node pointing at the ancestor.
		$this->threads->upsert(new RemoteThreadPost(
			objectId: 'https://remote.example/notes/missing-mid',
			authorId: self::BOB,
			content: 'fetched middle',
			publishedAt: Time::parse('2026-11-11T09:30:00Z'),
			fetchedAt: Time::parse('2026-11-11T10:30:00Z'),
			inReplyToId: 'https://remote.example/notes/ancestor',
			audience: Visibility::Public,
		));

		$items = $this->grouping->group([
			$this->remoteEntry('act-reply', 'https://remote.example/notes/9', 'deep reply', '2026-11-11T10:01:00Z', inReplyToId: 'https://remote.example/notes/missing-mid'),
		], self::VIEWER);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('https://remote.example/notes/ancestor', $group->rootRef);
		self::assertTrue($group->rootVerified);
		self::assertSame('fetched ancestor', $group->root?->content);
	}

	public function testALocalReplyToARemoteParentGroupsUnderTheRemoteRoot(): void
	{
		$this->remotePosts->insert(new RemotePost(
			'act-root', 'https://remote.example/notes/1', self::BOB, RemotePostKind::Post,
			'remote root', null, Time::parse('2026-11-11T10:00:00Z'),
			audience: Visibility::Public,
		));
		$this->posts->insert(new Post(
			'local-reply', 'carol', 'local answer', Visibility::Public,
			Time::parse('2026-11-11T10:01:00Z'),
			remoteParentObjectId: 'https://remote.example/notes/1',
			remoteParentAuthorId: self::BOB,
		));

		$items = $this->grouping->group([
			$this->entry('local-reply', 'carol', 'local answer', '2026-11-11T10:01:00Z', inReplyToId: 'https://remote.example/notes/1'),
			$this->remoteEntry('act-root', 'https://remote.example/notes/1', 'remote root', '2026-11-11T10:00:00Z'),
		], self::VIEWER);

		self::assertCount(2, $items);
		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('https://remote.example/notes/1', $group->rootRef);
		self::assertSame('remote root', $group->root?->content);
	}

	public function testARemoteReplyToALocalPostResolvesThroughItsCanonicalUrl(): void
	{
		$this->posts->insert($this->post('local-root', 'bob', 'local root', '2026-11-11T10:00:00Z'));
		$parentUrl = self::BASE . '/api/v1/posts/local-root';
		$this->remotePosts->insert(new RemotePost(
			'act-reply', 'https://remote.example/notes/7', self::BOB, RemotePostKind::Post,
			'remote answer', null, Time::parse('2026-11-11T10:01:00Z'),
			inReplyToId: $parentUrl,
		));

		$items = $this->grouping->group([
			$this->remoteEntry('act-reply', 'https://remote.example/notes/7', 'remote answer', '2026-11-11T10:01:00Z', inReplyToId: $parentUrl),
			$this->entry('local-root', 'bob', 'local root', '2026-11-11T10:00:00Z'),
		], self::VIEWER);

		self::assertCount(2, $items);
		self::assertSame('act-reply', $items[0]['entry']->id);
		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame('local-root', $group->rootRef);
		self::assertSame('local root', $group->root?->content);
		self::assertSame('local', $group->root?->kind);
	}

	public function testABoostOfAReplyJoinsTheConversation(): void
	{
		$this->posts->insert($this->post('root', 'bob', 'root', '2026-11-11T10:00:00Z'));
		$this->posts->insert($this->post('reply', 'carol', 'reply', '2026-11-11T10:01:00Z', inReplyToId: 'root'));

		$boost = new TimelineEntry(
			id: 'boost-1',
			authorId: 'dave',
			objectId: 'reply',
			objectAuthorId: 'carol',
			content: 'reply',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:02:00Z'),
			visibility: Visibility::Public,
			boostedBy: 'dave',
			inReplyToId: 'root',
		);

		$items = $this->grouping->group([
			$boost,
			$this->entry('reply', 'carol', 'reply', '2026-11-11T10:01:00Z', inReplyToId: 'root'),
			$this->entry('root', 'bob', 'root', '2026-11-11T10:00:00Z'),
		], self::VIEWER);

		self::assertCount(2, $items);
		self::assertSame('boost-1', $items[0]['entry']->id);
		self::assertSame('root', $items[1]['entry']->id);
		self::assertNull($items[1]['conversation']);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertSame(['reply'], array_map(
			static fn ($member): string => $member->id,
			$group->members,
		));
		self::assertContains('dave', $group->participants);
	}

	public function testCyclicParentsTerminateInsteadOfLooping(): void
	{
		// The repository does not validate reply graphs; a hostile or corrupt
		// pair of rows must still terminate the walk.
		$this->posts->insert($this->post('a', 'bob', 'a', '2026-11-11T10:00:00Z', inReplyToId: 'b'));
		$this->posts->insert($this->post('b', 'carol', 'b', '2026-11-11T10:01:00Z', inReplyToId: 'a'));

		$items = $this->grouping->group([
			$this->entry('a', 'bob', 'a', '2026-11-11T10:00:00Z', inReplyToId: 'b'),
		], self::VIEWER);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertFalse($group->rootVerified);
	}

	public function testChainsBeyondTheDepthBoundCollapseAtTheHighestKnownNode(): void
	{
		// root <- n1 <- n2 <- ... <- n9 <- leaf: nine hops exceeds the bound.
		$previous = 'root';
		$this->posts->insert($this->post('root', 'bob', 'root', '2026-11-11T09:00:00Z'));
		for ($i = 1; $i <= 9; ++$i) {
			$id = 'n' . $i;
			$this->posts->insert($this->post(
				$id, 'bob', 'node ' . $i,
				'2026-11-11T09:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . ':00Z',
				inReplyToId: $previous,
			));
			$previous = $id;
		}

		$items = $this->grouping->group([
			$this->entry('n9', 'bob', 'node 9', '2026-11-11T09:09:00Z', inReplyToId: 'n8'),
		], self::VIEWER);

		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertFalse($group->rootVerified);
		// The highest node reached inside the bound is the context, never
		// the unreachable true root.
		self::assertNotSame('root', $group->rootRef);
		self::assertNotNull($group->root);
	}

	public function testLongConversationsCollapseRepliesBeyondTheBound(): void
	{
		$this->posts->insert($this->post('root', 'bob', 'root', '2026-11-11T10:00:00Z'));
		$entries = [];
		for ($i = 1; $i <= ConversationGroup::MAX_REPLIES + 4; ++$i) {
			$id = 'reply-' . $i;
			$this->posts->insert($this->post(
				$id, 'bob', 'reply ' . $i,
				'2026-11-11T10:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . ':00Z',
				inReplyToId: 'root',
			));
			array_unshift($entries, $this->entry(
				$id, 'bob', 'reply ' . $i,
				'2026-11-11T10:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . ':00Z',
				inReplyToId: 'root',
			));
		}
		// The root is the oldest entry on the page.
		$entries[] = $this->entry('root', 'bob', 'root', '2026-11-11T10:00:00Z');

		$items = $this->grouping->group($entries, self::VIEWER);

		self::assertCount(2, $items);
		$group = $items[0]['conversation'];
		self::assertInstanceOf(ConversationGroup::class, $group);
		self::assertCount(ConversationGroup::MAX_REPLIES, $group->members);
		self::assertSame(3, $group->collapsedCount);
	}

	public function testIndependentEntriesAreUntouched(): void
	{
		$this->posts->insert($this->post('a', 'bob', 'a', '2026-11-11T10:00:00Z'));
		$this->posts->insert($this->post('b', 'carol', 'b', '2026-11-11T10:01:00Z'));

		$items = $this->grouping->group([
			$this->entry('b', 'carol', 'b', '2026-11-11T10:01:00Z'),
			$this->entry('a', 'bob', 'a', '2026-11-11T10:00:00Z'),
		], self::VIEWER);

		self::assertSame(['b', 'a'], array_map(
			static fn (array $item): string => $item['entry']->id,
			$items,
		));
		self::assertNull($items[0]['conversation']);
		self::assertNull($items[1]['conversation']);
	}

	private function post(
		string $id,
		string $authorId,
		string $content,
		string $publishedAt,
		?string $inReplyToId = null,
	): Post {
		return new Post(
			$id,
			$authorId,
			$content,
			Visibility::Public,
			Time::parse($publishedAt),
			inReplyToId: $inReplyToId,
		);
	}

	private function entry(
		string $id,
		string $authorId,
		string $content,
		string $publishedAt,
		?string $inReplyToId = null,
	): TimelineEntry {
		return TimelineEntry::fromPost($this->posts->find($id) ?? new Post(
			$id, $authorId, $content, Visibility::Public, Time::parse($publishedAt),
			inReplyToId: $inReplyToId,
		));
	}

	private function remoteEntry(
		string $id,
		string $objectId,
		string $content,
		string $publishedAt,
		?string $inReplyToId = null,
	): TimelineEntry {
		return new TimelineEntry(
			id: $id,
			authorId: self::BOB,
			objectId: $objectId,
			objectAuthorId: self::BOB,
			content: $content,
			contentWarning: null,
			publishedAt: Time::parse($publishedAt),
			inReplyToId: $inReplyToId,
		);
	}
}