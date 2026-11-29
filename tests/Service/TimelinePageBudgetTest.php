<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollowSchema;
use AlohaSocial\Core\Domain\Federation\BlockSchema;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\MuteSchema;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\AccountListSchema;
use AlohaSocial\Core\Domain\Timeline\PdoHomeTimelineRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

use function microtime;
use function sprintf;

/**
 * The recorded bounded-work fixture: a filter-heavy home page on SQLite must
 * stay inside its configured scan budget, measured in repository queries and
 * raw rows scanned, with a reproducible latency ceiling.
 */
final class TimelinePageBudgetTest extends TestCase
{
	private CountingConnection $db;

	private TimelineService $timelines;

	protected function setUp(): void
	{
		$this->db = new CountingConnection(new PdoConnection(new PDO('sqlite::memory:')));
		PostSchema::create($this->db);
		BoostSchema::create($this->db);
		PollSchema::create($this->db);
		FollowingSchema::create($this->db);
		AtprotoFollowSchema::create($this->db);
		RemotePostSchema::create($this->db);
		BlockSchema::create($this->db);
		MuteSchema::create($this->db);
		AccountListSchema::create($this->db);

		$this->timelines = new TimelineService(
			new PdoPostRepository($this->db),
			new PdoHomeTimelineRepository($this->db, new FrozenClock(Time::parse('2026-11-11T12:00:00Z'))),
			pageBudget: new TimelinePageBudget(200, 200, 50),
		);
	}

	public function testAModeratedRunScansAtMostTheConfiguredBudgetPerCall(): void
	{
		$posts = new PdoPostRepository($this->db);
		$base = Time::parse('2026-11-11T10:00:00Z');
		for ($index = 0; $index < 120; ++$index) {
			$posts->insert(new Post(
				'post-' . $index,
				'alice',
				'content ' . $index,
				Visibility::Public,
				$base->modify('+' . $index . ' seconds'),
			));
		}

		// Every row is rejected by instance moderation, so each call scans the
		// full budget without producing an entry.
		$this->timelines = new TimelineService(
			$posts,
			new PdoHomeTimelineRepository($this->db, new FrozenClock(Time::parse('2026-11-11T12:00:00Z'))),
			moderation: new class implements ModerationPolicy {
				public function allowsActor(string $actorId): bool
				{
					return false;
				}

				public function allowsDomain(string $domain): bool
				{
					return false;
				}

				public function allowsFederation(string $actorId): bool
				{
					return false;
				}
			},
			pageBudget: new TimelinePageBudget(200, 200, 50),
		);

		$this->db->reset();
		$started = microtime(true);
		$page = $this->timelines->homePage('alice', 40);
		$elapsed = microtime(true) - $started;

		self::assertSame(50, $page->scanned);
		self::assertSame([], $page->entries);
		self::assertFalse($page->exhausted);
		self::assertNotNull($page->cursor);
		// Two repository round-trips of at most the remaining budget each; the
		// hidden-domain lookup is skipped without a repository.
		self::assertLessThanOrEqual(3, $this->db->queries);
		self::assertLessThan(1.0, $elapsed, 'a bounded page must stay fast: ' . sprintf('%.3fs', $elapsed));

		// The raw cursor continues through the moderated run: three bounded
		// pages cover all 120 rows and only the last reports exhaustion.
		$totalScanned = $page->scanned;
		$cursor = $page->cursor;
		$pages = 1;
		while (!$page->exhausted && $pages < 10) {
			$page = $this->timelines->homePage(
				'alice',
				40,
				$cursor === null ? null : Time::format($cursor->publishedAt),
				$cursor?->id,
			);
			$totalScanned += $page->scanned;
			$cursor = $page->cursor;
			++$pages;
		}

		self::assertTrue($page->exhausted);
		self::assertSame(120, $totalScanned);
		self::assertSame(3, $pages);
	}

	public function testAnAllowedTimelineStillFillsItsPageInOneScan(): void
	{
		$posts = new PdoPostRepository($this->db);
		$base = Time::parse('2026-11-11T10:00:00Z');
		for ($index = 0; $index < 60; ++$index) {
			$posts->insert(new Post(
				'post-' . $index,
				'alice',
				'content ' . $index,
				Visibility::Public,
				$base->modify('+' . $index . ' seconds'),
			));
		}

		$this->db->reset();
		$page = $this->timelines->homePage('alice', 40);

		self::assertCount(40, $page->entries);
		self::assertSame(40, $page->scanned);
		self::assertFalse($page->exhausted);
		self::assertSame(1, $this->db->queries);
	}
}

/**
 * A Connection decorator that counts statements, so a test can pin the query
 * cost of one bounded page without a profiler.
 */
final class CountingConnection implements Connection
{
	public int $queries = 0;

	public function __construct(
		private readonly Connection $inner,
	) {
	}

	public function reset(): void
	{
		$this->queries = 0;
	}

	public function execute(string $sql, array $parameters = []): int
	{
		++$this->queries;

		return $this->inner->execute($sql, $parameters);
	}

	public function fetchAll(string $sql, array $parameters = []): array
	{
		++$this->queries;

		return $this->inner->fetchAll($sql, $parameters);
	}

	public function fetchOne(string $sql, array $parameters = []): ?array
	{
		++$this->queries;

		return $this->inner->fetchOne($sql, $parameters);
	}

	public function fetchValue(string $sql, array $parameters = []): mixed
	{
		++$this->queries;

		return $this->inner->fetchValue($sql, $parameters);
	}

	public function transaction(callable $work): mixed
	{
		return $this->inner->transaction($work);
	}

	public function driver(): string
	{
		return $this->inner->driver();
	}
}
