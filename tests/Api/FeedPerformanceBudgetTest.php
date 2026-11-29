<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Tests\Support\CountingConnection;
use AlohaSocial\Core\Tests\Support\FeedBenchmark;
use AlohaSocial\Core\Tests\Support\FeedCorpus;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

use function microtime;
use function sprintf;

/**
 * The feed performance gate: on the seeded corpus every feed path must stay
 * inside a deterministic query/row budget, with latency only as a coarse
 * backstop.
 *
 * Query counts do not depend on hardware, so the budgets sit just above the
 * measured baseline (docs/guides/feed-performance.md) and fail on any
 * per-entry query regression — an N+1 or an unbounded scan — long before a
 * wall-clock assertion could notice. Latency gets a generous ceiling because
 * in-memory SQLite timings are noisy; it exists to catch pathological
 * blowups, not to grade speed.
 */
final class FeedPerformanceBudgetTest extends TestCase
{
	/**
	 * Measured baseline on the reference corpus (seed 170): queries per
	 * first-page request. Budgets keep ~25% headroom for legitimate changes.
	 */
	private const QUERY_BUDGETS = [
		'home' => 200,
		'home-cursor' => 190,
		'public' => 130,
		'tag' => 130,
		'followed-tags' => 130,
		'remote-post' => 15,
	];

	/** Returned rows per request; the proxy for rows a page materializes. */
	private const ROW_BUDGETS = [
		'home' => 220,
		'home-cursor' => 220,
		'public' => 160,
		'tag' => 160,
		'followed-tags' => 160,
		'remote-post' => 10,
	];

	/** Coarse latency backstop; measured p95 is single-digit milliseconds. */
	private const LATENCY_BUDGET_SECONDS = 1.0;

	/**
	 * @var array{pdo: \PDO, database: \AlohaSocial\Core\Platform\Db\PdoConnection, counting: CountingConnection, app: \AlohaSocial\Core\Application, corpus: \AlohaSocial\Core\Tests\Support\FeedCorpusSummary}|null
	 */
	private static ?array $fixture = null;

	public static function tearDownAfterClass(): void
	{
		self::$fixture = null;
	}

	private static function fixture(): array
	{
		return self::$fixture ??= FeedBenchmark::build();
	}

	public function testEveryFeedPathStaysWithinItsQueryBudget(): void
	{
		$fixture = self::fixture();
		$paths = FeedBenchmark::paths();

		// Prime the cursor path once so its request is a real second page.
		$first = FeedBenchmark::measure(
			$fixture['app'],
			$fixture['counting'],
			$paths['home']($fixture['corpus']),
		);
		$body = $first['response']->decodedBody();
		self::assertTrue($body['has_more']);
		$paths['home-cursor'] = static fn (): Request => new Request(
			method: 'GET',
			path: '/api/v1/timelines/home',
			query: [
				'limit' => '20',
				'before' => (string) $body['next_before'],
				'before_id' => (string) $body['next_before_id'],
			],
			userId: $fixture['corpus']->reader,
			scopes: ['read'],
		);

		foreach ($paths as $name => $make) {
			$request = $make($fixture['corpus']);
			$started = microtime(true);
			$measurement = FeedBenchmark::measure($fixture['app'], $fixture['counting'], $request);
			$elapsed = microtime(true) - $started;

			self::assertSame(
				200,
				$measurement['response']->status,
				sprintf('%s responded %d', $name, $measurement['response']->status),
			);
			self::assertLessThanOrEqual(
				self::QUERY_BUDGETS[$name],
				$measurement['queries'],
				sprintf('%s issued %d queries (budget %d)', $name, $measurement['queries'], self::QUERY_BUDGETS[$name]),
			);
			self::assertLessThanOrEqual(
				self::ROW_BUDGETS[$name],
				$measurement['rows'],
				sprintf('%s returned %d rows (budget %d)', $name, $measurement['rows'], self::ROW_BUDGETS[$name]),
			);
			self::assertLessThan(
				self::LATENCY_BUDGET_SECONDS,
				$elapsed,
				sprintf('%s took %.3fs', $name, $elapsed),
			);
		}
	}

	public function testTheHomeScanBudgetHoldsOnTheSeededCorpus(): void
	{
		$fixture = self::fixture();

		$page = $fixture['app']->timelines->homePage($fixture['corpus']->reader, 20);

		self::assertCount(20, $page->entries);
		self::assertLessThanOrEqual(60, $page->scanned);
		self::assertFalse($page->exhausted);
	}

	public function testTheSeededCorpusIsReproducible(): void
	{
		$first = FeedCorpus::seed(TestDatabase::create(), options: ['localPosts' => 60, 'remotePosts' => 40]);
		$second = FeedCorpus::seed(TestDatabase::create(), options: ['localPosts' => 60, 'remotePosts' => 40]);

		self::assertSame($first->seed, $second->seed);
		self::assertSame($first->remotePostObjectId, $second->remotePostObjectId);
		self::assertSame($first->followedTags, $second->followedTags);
		self::assertSame($first->followedActors, $second->followedActors);
		self::assertNotNull($first->remotePostObjectId);
	}
}
