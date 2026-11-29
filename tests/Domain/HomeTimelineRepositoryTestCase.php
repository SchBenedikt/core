<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Timeline\HomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both combined home-timeline repositories must satisfy.
 *
 * The important edge is that a local public post from somebody the reader does
 * not follow must not appear: the home timeline is the follow graph plus the
 * reader's own posts, not the public timeline.
 */
abstract class HomeTimelineRepositoryTestCase extends TestCase
{
	private const BOB = 'https://remote.example/users/bob';

	private const DAVE = 'https://remote.example/users/dave';

	abstract protected function repository(): HomeTimelineRepository;

	abstract protected function addPost(Post $post): void;

	abstract protected function addBoost(Boost $boost): void;

	abstract protected function addRemote(RemotePost $remote): void;

	abstract protected function follow(string $localUserId, string $actorId): void;

	abstract protected function block(string $localUserId, string $actorId): void;

	abstract protected function mute(string $localUserId, string $actorId, ?string $expiresAt = null): void;

	abstract protected function deleteRemote(string $activityId, string $actorId): void;

	public function testOwnAndFollowedRemoteEntriesAreMergedInTimeOrder(): void
	{
		$this->seed();

		$entries = $this->repository()->forUser('alice', 10);

		self::assertSame(
			['remote-boost', 'remote-post', 'own-public', 'own-private'],
			$this->ids($entries),
		);

		$boost = $entries[0];
		self::assertTrue($boost->isBoost());
		self::assertSame('boost', $boost->toArray()['kind']);
		self::assertSame(self::BOB, $boost->boostedBy);
		self::assertSame(self::DAVE, $boost->objectAuthorId);
		self::assertNull($boost->visibility);
		self::assertSame('boosted content', $boost->content);

		$remote = $entries[1];
		self::assertFalse($remote->isBoost());
		self::assertSame(self::BOB, $remote->authorId);
		self::assertSame('remote content', $remote->content);
		self::assertNull($remote->visibility);

		self::assertSame(Visibility::Public, $entries[2]->visibility);
		self::assertSame(Visibility::Followers, $entries[3]->visibility);
	}

	public function testLocalBoostsAppearInTheBoostersHomeTimelineWithTheOriginalPost(): void
	{
		$this->seed();
		$this->addBoost(new Boost(
			'local-boost',
			'alice',
			'other-local',
			Time::parse('2026-11-11T10:05:30Z'),
		));

		$entries = $this->repository()->forUser('alice', 10);
		$ids = $this->ids($entries);
		self::assertSame('local-boost', $ids[0]);

		$boost = $entries[0];
		self::assertTrue($boost->isBoost());
		self::assertSame('alice', $boost->boostedBy);
		self::assertSame('other-local', $boost->objectId);
		self::assertSame('bob', $boost->objectAuthorId);
		self::assertSame('local bob content', $boost->content);
		self::assertNotContains('local-boost', $this->ids($this->repository()->forUser('carol', 10)));
	}

	public function testPageShowsAnObjectOnlyOnceAcrossOriginalsAndBoosts(): void
	{
		$this->seed();
		$this->follow('alice', self::DAVE);
		$this->follow('alice', 'https://remote.example/users/eve');
		$this->addRemote($this->remote(
			'repeat-original-boost', 'note-1', self::DAVE, 'repeated original',
			'2026-11-11T10:07:00Z', RemotePostKind::Boost, self::BOB,
		));
		$this->addRemote($this->remote(
			'repeat-boost-a', 'note-4', self::DAVE, 'repeated boost',
			'2026-11-11T10:08:00Z', RemotePostKind::Boost, self::DAVE,
		));
		$this->addRemote($this->remote(
			'repeat-boost-b', 'note-4', 'https://remote.example/users/eve', 'repeated boost',
			'2026-11-11T10:07:30Z', RemotePostKind::Boost, self::DAVE,
		));

		$entries = $this->repository()->forUser('alice', 20);
		$ids = $this->ids($entries);

		self::assertNotContains('repeat-original-boost', $ids);
		self::assertContains('remote-post', $ids);
		self::assertContains('repeat-boost-a', $ids);
		self::assertNotContains('repeat-boost-b', $ids);
	}

	public function testBlocksHideTheOriginalAuthorBehindALocalBoost(): void
	{
		$this->seed();
		$this->addBoost(new Boost(
			'local-boost',
			'alice',
			'other-local',
			Time::parse('2026-11-11T10:05:30Z'),
		));

		$this->block('alice', 'bob');
		self::assertNotContains('local-boost', $this->ids($this->repository()->forUser('alice', 10)));
	}

	public function testMutesHideTheOriginalAuthorBehindALocalBoost(): void
	{
		$this->seed();
		$this->addBoost(new Boost(
			'local-boost',
			'alice',
			'other-local',
			Time::parse('2026-11-11T10:05:30Z'),
		));

		$this->mute('alice', 'bob');
		self::assertNotContains('local-boost', $this->ids($this->repository()->forUser('alice', 10)));
	}

	public function testLocalBoostsUseTheirOwnTimestampAndIdForCursorPaging(): void
	{
		$this->seed();
		$publishedAt = Time::parse('2026-11-11T10:05:30Z');
		// Two boosts of different objects at the same second: the id tie-break
		// decides their order. (A boost of the reader's own post would be
		// suppressed canonically — the original always renders instead.)
		$this->addPost($this->post('other-local-2', 'bob', 'more local content', '2026-11-11T10:03:30Z'));
		$this->addBoost(new Boost('local-boost-z', 'alice', 'other-local', $publishedAt));
		$this->addBoost(new Boost('local-boost-a', 'alice', 'other-local-2', $publishedAt));

		$firstPage = $this->repository()->forUser('alice', 1);
		self::assertSame(['local-boost-z'], $this->ids($firstPage));

		$nextPage = $this->repository()->forUser(
			'alice',
			1,
			new TimelineCursor($firstPage[0]->publishedAt, $firstPage[0]->id),
		);
		self::assertSame(['local-boost-a'], $this->ids($nextPage));
	}

	public function testAnArchivedOwnPostIsAbsentFromTheHomeTimeline(): void
	{
		$this->addPost($this->post('archived-own', 'alice', 'hidden content', '2026-11-11T10:02:00Z')
			->withArchivedAt(Time::parse('2026-11-11T11:00:00Z')));
		$this->addPost($this->post('visible-own', 'alice', 'visible content', '2026-11-11T10:03:00Z'));

		$ids = $this->ids($this->repository()->forUser('alice', 10));

		self::assertNotContains('archived-own', $ids);
		self::assertContains('visible-own', $ids);
	}

	public function testHideRepliesFiltersLocalAndRemoteEntriesBeforeTheLimit(): void
	{
		$this->addPost($this->post('local-root', 'alice', 'root', '2026-11-11T10:01:00Z'));
		$this->addPost(new Post(
			'local-reply', 'alice', 'reply', Visibility::Public,
			Time::parse('2026-11-11T10:04:00Z'), inReplyToId: 'local-root',
		));
		$this->addRemote($this->remote(
			'remote-root', 'remote-note-root', self::BOB, 'remote root',	'2026-11-11T10:02:00Z',
		));
		$this->addRemote($this->remote(
			'remote-reply', 'remote-note-reply', self::BOB, 'remote reply', '2026-11-11T10:05:00Z',
			inReplyToId: 'remote-note-root',
		));
		$this->follow('alice', self::BOB);

		self::assertSame(
			['remote-root', 'local-root'],
			$this->ids($this->repository()->forUser('alice', 2, hideReplies: true)),
		);
	}

	public function testHideBoostsRemovesLocalAndRemoteBoostEntries(): void
	{
		$this->seed();
		$this->addBoost(new Boost(
			'local-boost',
			'alice',
			'other-local',
			Time::parse('2026-11-11T10:05:30Z'),
		));

		$ids = $this->ids($this->repository()->forUser('alice', 10, hideBoosts: true));

		self::assertNotContains('remote-boost', $ids);
		self::assertNotContains('local-boost', $ids);
		self::assertContains('remote-post', $ids);
		self::assertContains('own-public', $ids);
		self::assertContains('own-private', $ids);
	}

	public function testUnfollowedLocalPostsAndUnfollowedRemotePostsAreAbsent(): void
	{
		$this->seed();

		$entries = $this->repository()->forUser('alice', 10);

		self::assertNotContains('other-local', $this->ids($entries));
		self::assertNotContains('remote-eve', $this->ids($entries));
	}

	public function testBeforeIsExclusiveAndLimitIsApplied(): void
	{
		$this->seed();

		self::assertSame(
			['remote-post', 'own-public', 'own-private'],
			$this->ids($this->repository()->forUser('alice', 10, Time::parse('2026-11-11T10:05:00Z'))),
		);
		self::assertSame(
			['remote-boost', 'remote-post'],
			$this->ids($this->repository()->forUser('alice', 2)),
		);
	}

	public function testIdAwareCursorKeepsEntriesFromTheSameSecond(): void
	{
		$this->addPost($this->post('local-a', 'alice', 'first', '2026-11-11T10:05:00Z'));
		$this->addPost($this->post('local-b', 'alice', 'second', '2026-11-11T10:05:00Z'));
		$this->addRemote($this->remote(
			'remote-c',
			'note-c',
			self::BOB,
			'remote third',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Post,
		));
		$this->follow('alice', self::BOB);

		$entries = $this->repository()->forUser(
			'alice',
			10,
			new TimelineCursor(Time::parse('2026-11-11T10:05:00Z'), 'remote-c'),
		);

		self::assertSame(['local-b', 'local-a'], $this->ids($entries));
	}

	public function testDeletingARemotePostRemovesOnlyThatEntry(): void
	{
		$this->seed();
		$this->deleteRemote('remote-post', self::BOB);

		$ids = $this->ids($this->repository()->forUser('alice', 10));

		self::assertNotContains('remote-post', $ids);
		self::assertContains('remote-boost', $ids);
	}

	public function testABlockedActorIsHiddenOnlyForTheReaderWhoBlockedIt(): void
	{
		$this->seed();
		$this->block('alice', self::BOB);

		$alice = $this->repository()->forUser('alice', 10);
		self::assertNotContains('remote-post', $this->ids($alice));
		self::assertNotContains('remote-boost', $this->ids($alice));
		self::assertContains('own-public', $this->ids($alice));

		$this->follow('carol', self::BOB);
		$this->addPost($this->post('carol-own', 'carol', 'carol content', '2026-11-11T10:07:00Z'));

		$carol = $this->repository()->forUser('carol', 10);
		self::assertContains('remote-post', $this->ids($carol));
		self::assertContains('carol-own', $this->ids($carol));
	}

	public function testABlockedObjectAuthorHidesABoostEvenWhenTheBoosterIsNotBlocked(): void
	{
		$this->seed();
		$this->block('alice', self::DAVE);

		$ids = $this->ids($this->repository()->forUser('alice', 10));

		self::assertNotContains('remote-boost', $ids);
		self::assertContains('remote-post', $ids);
	}

	public function testAMutedActorIsHiddenOnlyForTheReaderWhoMutedIt(): void
	{
		$this->seed();
		$this->mute('alice', self::BOB);

		$alice = $this->repository()->forUser('alice', 10);
		self::assertNotContains('remote-post', $this->ids($alice));
		self::assertNotContains('remote-boost', $this->ids($alice));
		self::assertContains('own-public', $this->ids($alice));

		$this->follow('carol', self::BOB);

		$carol = $this->repository()->forUser('carol', 10);
		self::assertContains('remote-post', $this->ids($carol));
		self::assertContains('remote-boost', $this->ids($carol));
	}

	public function testAMutedObjectAuthorHidesABoostEvenWhenTheBoosterIsNotMuted(): void
	{
		$this->seed();
		$this->mute('alice', self::DAVE);

		$ids = $this->ids($this->repository()->forUser('alice', 10));

		self::assertNotContains('remote-boost', $ids);
		self::assertContains('remote-post', $ids);
	}

	public function testAnExpiredMuteDoesNotHideAnything(): void
	{
		$this->seed();
		$this->mute('alice', self::BOB, '2000-01-01T00:00:00Z');

		$ids = $this->ids($this->repository()->forUser('alice', 10));

		self::assertContains('remote-post', $ids);
		self::assertContains('remote-boost', $ids);
	}

	public function testTheTimelineIsScopedToTheReader(): void
	{
		$this->seed();
		$this->follow('carol', self::BOB);
		$this->addPost($this->post('carol-own', 'carol', 'carol content', '2026-11-11T10:07:00Z'));

		$carol = $this->repository()->forUser('carol', 10);

		self::assertContains('carol-own', $this->ids($carol));
		self::assertContains('remote-post', $this->ids($carol));
		self::assertNotContains('own-public', $this->ids($carol));
	}

	public function testACompletePageWalkShowsEachObjectOnceWhenABoostAndItsOriginalAreSplitAcrossPages(): void
	{
		$this->seed();
		$this->follow('alice', self::DAVE);
		// The original is the oldest entry and the boost the newest, so a
		// one-row page puts them three pages apart. Canonical dedup must
		// still suppress the boost: the original wins wherever it lands.
		$this->addRemote($this->remote(
			'paged-original', 'note-paged', self::BOB, 'paged content',
			'2026-11-11T09:00:00Z',
		));
		$this->addRemote($this->remote(
			'paged-boost', 'note-paged', self::BOB, 'paged content',
			'2026-11-11T10:09:00Z', RemotePostKind::Boost, self::DAVE,
		));

		$ids = $this->walkAllPages('alice', 1);

		self::assertContains('paged-original', $ids);
		self::assertNotContains('paged-boost', $ids);
		self::assertSame($ids, array_values(array_unique($ids)), 'an entry repeated across pages');
	}

	public function testDuplicateCreatesOfOneObjectRenderOnlyTheNewestAcrossPages(): void
	{
		$this->follow('alice', self::BOB);
		$this->addRemote($this->remote(
			'duplicate-old', 'note-duplicate', self::BOB, 'created twice',
			'2026-11-11T10:00:00Z',
		));
		$this->addRemote($this->remote(
			'duplicate-new', 'note-duplicate', self::BOB, 'created twice',
			'2026-11-11T10:05:00Z',
		));

		$ids = $this->walkAllPages('alice', 1);

		self::assertContains('duplicate-new', $ids);
		self::assertNotContains('duplicate-old', $ids);
	}

	public function testDuplicateCreatesWithIdenticalTimestampsPickTheSameWinnerOnEveryPage(): void
	{
		$this->follow('alice', self::BOB);
		$this->addRemote($this->remote(
			'duplicate-tie-a', 'note-tie', self::BOB, 'same second',
			'2026-11-11T10:05:00Z',
		));
		$this->addRemote($this->remote(
			'duplicate-tie-b', 'note-tie', self::BOB, 'same second',
			'2026-11-11T10:05:00Z',
		));

		// Timeline order breaks the second tie by descending activity id, so
		// 'duplicate-tie-b' is canonical no matter where the page boundary falls.
		$ids = $this->walkAllPages('alice', 1);

		self::assertContains('duplicate-tie-b', $ids);
		self::assertNotContains('duplicate-tie-a', $ids);
	}

	public function testOnlyTheNewestBoostOfAnObjectSurvivesPagination(): void
	{
		$this->follow('alice', self::DAVE);
		$this->follow('alice', 'https://remote.example/users/eve');
		$this->addRemote($this->remote(
			'boost-newest', 'note-boosts', self::DAVE, 'boosted thrice',
			'2026-11-11T10:08:00Z', RemotePostKind::Boost, self::DAVE,
		));
		$this->addRemote($this->remote(
			'boost-older', 'note-boosts', 'https://remote.example/users/eve', 'boosted thrice',
			'2026-11-11T10:02:00Z', RemotePostKind::Boost, self::DAVE,
		));

		$ids = $this->walkAllPages('alice', 1);

		self::assertContains('boost-newest', $ids);
		self::assertNotContains('boost-older', $ids);
	}

	public function testIdenticalContentOnDifferentObjectsIsNeverMerged(): void
	{
		$this->follow('alice', self::BOB);
		$this->follow('alice', self::DAVE);
		$this->addRemote($this->remote(
			'object-one', 'note-one', self::BOB, 'exactly the same words',
			'2026-11-11T10:00:00Z',
		));
		$this->addRemote($this->remote(
			'object-two', 'note-two', self::DAVE, 'exactly the same words',
			'2026-11-11T10:01:00Z',
		));

		$ids = $this->walkAllPages('alice', 10);

		// Dedup keys on object identity, never on text: two unrelated objects
		// that happen to carry identical content both stay in the timeline.
		self::assertContains('object-one', $ids);
		self::assertContains('object-two', $ids);
	}

	/**
	 * Pages the repository to exhaustion with a fixed page size and returns
	 * every entry id in the order the pages produced them.
	 *
	 * @return list<string>
	 */
	private function walkAllPages(string $userId, int $limit): array
	{
		$ids = [];
		$cursor = null;
		for ($page = 0; $page < 50; ++$page) {
			$entries = $this->repository()->forUser($userId, $limit, $cursor);
			if ($entries === []) {
				break;
			}
			foreach ($entries as $entry) {
				$ids[] = $entry->id;
			}
			$last = $entries[array_key_last($entries)];
			$next = new TimelineCursor($last->publishedAt, $last->id);
			if ($cursor !== null
				&& $next->publishedAt == $cursor->publishedAt
				&& strcmp($next->id, $cursor->id) >= 0
			) {
				self::fail('the cursor did not advance between pages');
			}
			$cursor = $next;
		}

		return $ids;
	}

	private function seed(): void
	{
		$this->addPost($this->post('own-private', 'alice', 'private content', '2026-11-11T10:00:00Z', Visibility::Followers));
		$this->addPost($this->post('own-public', 'alice', 'public content', '2026-11-11T10:02:00Z'));
		$this->addPost($this->post('other-local', 'bob', 'local bob content', '2026-11-11T10:03:00Z'));

		$this->follow('alice', self::BOB);

		$this->addRemote($this->remote(
			'remote-post',
			'note-1',
			self::BOB,
			'remote content',
			'2026-11-11T10:04:00Z',
			RemotePostKind::Post,
		));
		$this->addRemote($this->remote(
			'remote-boost',
			'note-2',
			self::BOB,
			'boosted content',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
			self::DAVE,
		));
		$this->addRemote($this->remote(
			'remote-eve',
			'note-3',
			'https://remote.example/users/eve',
			'eve content',
			'2026-11-11T10:06:00Z',
		));
	}

	private function post(
		string $id,
		string $authorId,
		string $content,
		string $publishedAt,
		Visibility $visibility = Visibility::Public,
	): Post {
		return new Post($id, $authorId, $content, $visibility, Time::parse($publishedAt));
	}

	private function remote(
		string $activityId,
		string $objectId,
		string $actorId,
		string $content,
		string $publishedAt,
		RemotePostKind $kind = RemotePostKind::Post,
		?string $objectAuthorId = null,
		?string $inReplyToId = null,
	): RemotePost {
		return new RemotePost(
			$activityId,
			$objectId,
			$actorId,
			$kind,
			$content,
			null,
			Time::parse($publishedAt),
			$objectAuthorId ?? $actorId,
			inReplyToId: $inReplyToId,
		);
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return list<string>
	 */
	private function ids(array $entries): array
	{
		return array_map(static fn (TimelineEntry $entry): string => $entry->id, $entries);
	}
}
