<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Timeline\HomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\PdoHomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\CountingConnection;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * PostgreSQL-parity checks that run on the SQLite CI driver.
 *
 * Issue #148 asks the timeline pagination to stay correct and bounded on a
 * real relational database, not only in the in-memory adapter. These tests
 * pin the two properties the SQL adapter must hold on every supported
 * driver: one bounded SELECT per page however many rows deduplication
 * discards, and a cursor walk that survives rows being inserted or deleted
 * between page fetches.
 */
final class PdoHomeTimelinePaginationTest extends TestCase
{
	private const BOB = 'https://remote.example/users/bob';

	private const DAVE = 'https://remote.example/users/dave';

	private const EVE = 'https://remote.example/users/eve';

	private CountingConnection $connection;

	private PdoRemotePostRepository $remotePosts;

	private PdoFollowingRepository $following;

	private HomeTimelineRepository $repository;

	private int $followCounter = 0;

	protected function setUp(): void
	{
		$this->connection = new CountingConnection(TestDatabase::create());
		$this->remotePosts = new PdoRemotePostRepository($this->connection);
		$this->following = new PdoFollowingRepository($this->connection);
		$this->repository = new PdoHomeTimelineRepository($this->connection);
	}

	public function testEveryPageIsOneBoundedSelectOnADuplicatesHeavyFixture(): void
	{
		$this->follow('alice', self::BOB);
		$this->follow('alice', self::DAVE);
		$this->follow('alice', self::EVE);

		// Sixty objects, each created twice by each of three actors and
		// boosted once per actor: 540 rows collapse to 60 timeline entries.
		// Deduplication happens inside the page query, so walking every page
		// must cost exactly one SELECT per fetch — never a rescan.
		for ($object = 0; $object < 60; ++$object) {
			$objectId = 'note-dup-' . $object;
			$publishedAt = $this->stamp(10, $object % 60, $object);
			foreach ([self::BOB, self::DAVE, self::EVE] as $actorId) {
				foreach (['a', 'b'] as $suffix) {
					$this->addRemote($this->remote(
						'create-' . $actorId . '-' . $object . '-' . $suffix,
						$objectId,
						$actorId,
						'duplicate ' . $object,
						$publishedAt,
					));
				}
				$this->addRemote($this->remote(
					'boost-' . $actorId . '-' . $object,
					$objectId,
					$actorId,
					'duplicate ' . $object,
					$this->stamp(11, $object % 60, $object),
					RemotePostKind::Boost,
					self::DAVE,
				));
			}
		}

		$fetches = 0;
		$ids = $this->walkAllPages('alice', 25, $fetches);

		self::assertCount(60, $ids);
		self::assertSame($ids, array_values(array_unique($ids)), 'an entry repeated across pages');
		// One bounded SELECT per page fetch, plus the single empty fetch that
		// ends the walk. Reads never touch execute/fetchOne/fetchValue.
		self::assertSame($fetches, $this->connection->fetchAlls());
		self::assertSame(0, $this->connection->fetchOnes());
		self::assertSame(0, $this->connection->fetchValues());
	}

	public function testCursorWalkSurvivesInsertsAndDeletesBetweenPages(): void
	{
		$this->follow('alice', self::BOB);

		// Forty remote posts: post-39 is newest, post-0 oldest.
		for ($i = 0; $i < 40; ++$i) {
			$this->addRemote($this->remote(
				'post-' . $i,
				'note-' . $i,
				self::BOB,
				'content ' . $i,
				$this->stamp(11, 0, 39 - $i),
			));
		}

		$pageSize = 10;
		$firstPage = $this->repository->forUser('alice', $pageSize);
		self::assertCount($pageSize, $firstPage);
		$seen = $this->ids($firstPage);

		$last = $firstPage[array_key_last($firstPage)];
		$cursor = new TimelineCursor($last->publishedAt, $last->id);

		// Concurrent writers between page fetches: three rows newer than the
		// cursor (they must not leak into the remaining pages) and deletions
		// of rows that would have opened pages two and three, plus one row
		// page one already returned.
		for ($i = 0; $i < 3; ++$i) {
			$this->addRemote($this->remote(
				'concurrent-' . $i,
				'note-concurrent-' . $i,
				self::BOB,
				'concurrent ' . $i,
				$this->stamp(12, 0, $i),
			));
		}
		$deletedAt = Time::parse('2026-11-11T12:30:00Z');
		foreach (['post-29', 'post-28', 'post-19', $seen[0]] as $activityId) {
			$this->remotePosts->softDeleteByActivityId($activityId, self::BOB, $deletedAt);
		}

		$pages = 1;
		while (true) {
			$entries = $this->repository->forUser('alice', $pageSize, $cursor);
			if ($entries === []) {
				break;
			}
			++$pages;
			foreach ($entries as $entry) {
				self::assertNotContains($entry->id, $seen, 'an entry repeated across pages');
				self::assertNotContains($entry->id, ['post-29', 'post-28', 'post-19'], 'a deleted row reappeared');
				self::assertStringStartsNotWith('concurrent-', $entry->id, 'a concurrent insert leaked into a later page');
				$seen[] = $entry->id;
			}
			$last = $entries[array_key_last($entries)];
			$next = new TimelineCursor($last->publishedAt, $last->id);
			self::assertTrue(
				$next->publishedAt < $cursor->publishedAt
					|| ($next->publishedAt == $cursor->publishedAt && strcmp($next->id, $cursor->id) < 0),
				'the cursor did not move backwards',
			);
			$cursor = $next;
			self::assertLessThan(10, $pages, 'pagination did not terminate');
		}

		// 40 seeded minus 3 deleted below the cursor = 37 entries; the
		// concurrent inserts sit above the cursor and never appear.
		self::assertCount(37, $seen);
	}

	/**
	 * Deterministic second-precision timestamps so page order is predictable.
	 */
	private function stamp(int $hour, int $minute, int $second): DateTimeImmutable
	{
		return Time::parse(sprintf('2026-11-11T%02d:%02d:%02dZ', $hour, $minute, $second));
	}

	private function remote(
		string $activityId,
		string $objectId,
		string $actorId,
		string $content,
		DateTimeImmutable $publishedAt,
		RemotePostKind $kind = RemotePostKind::Post,
		?string $objectAuthorId = null,
	): RemotePost {
		return new RemotePost(
			$activityId,
			$objectId,
			$actorId,
			$kind,
			$content,
			null,
			$publishedAt,
			$objectAuthorId ?? $actorId,
		);
	}

	private function addRemote(RemotePost $remote): void
	{
		$this->remotePosts->insert($remote);
	}

	private function follow(string $localUserId, string $actorId): void
	{
		$this->following->insert(new FollowedActor(
			'f' . ++$this->followCounter,
			$localUserId,
			$actorId,
			$actorId . '/inbox',
			Time::parse('2026-11-11T09:00:00Z'),
		));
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

	/**
	 * Pages the repository to exhaustion, counting the page fetches.
	 *
	 * @return list<string>
	 */
	private function walkAllPages(string $userId, int $limit, ?int &$fetches = null): array
	{
		$ids = [];
		$cursor = null;
		$fetches = 0;
		for ($page = 0; $page < 50; ++$page) {
			++$fetches;
			$entries = $this->repository->forUser($userId, $limit, $cursor);
			if ($entries === []) {
				break;
			}
			foreach ($entries as $entry) {
				$ids[] = $entry->id;
			}
			$last = $entries[array_key_last($entries)];
			$cursor = new TimelineCursor($last->publishedAt, $last->id);
		}

		return $ids;
	}
}
