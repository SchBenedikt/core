<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Api\HomeTimelineHandler;
use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Filter\InMemoryFilterRuleRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\InMemoryHomeTimelineRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_merge;
use function count;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Bounded feed pagination: the scan budgets are host-configurable and a long
 * run of filtered-out entries still pages through correctly.
 */
final class TimelinePaginationBudgetTest extends TestCase
{
	private FrozenClock $clock;

	private Application $app;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://localhost:8080',
				'timeline.filter_scan_limit' => '4',
				'timeline.page_scan_limit' => '3',
			]]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			activityLog: new InMemoryActivityLog(),
		);
	}

	public function testTheHomeFilterScanBudgetIsConfigurable(): void
	{
		$visible = $this->createPost('ordinary post');
		for ($index = 0; $index < 10; ++$index) {
			$this->clock->advance(1);
			$this->createPost('secret item ' . $index);
		}
		$this->createFilter('hide', ['home'], 'secret');

		// The configured budget is four raw rows per request: the ten hidden
		// posts newer than the visible one take three requests to cross.
		$pages = $this->pageHome(1);

		self::assertCount(3, $pages);
		self::assertSame([], $pages[0]['posts']);
		self::assertTrue($pages[0]['has_more']);
		self::assertSame([], $pages[1]['posts']);
		self::assertTrue($pages[1]['has_more']);
		self::assertSame([$visible], array_column($pages[2]['posts'], 'id'));
		self::assertFalse($pages[2]['has_more']);
	}

	public function testThePublicPageScanBudgetIsConfigurable(): void
	{
		$visible = $this->createPost('ordinary public post');
		for ($index = 0; $index < 6; ++$index) {
			$this->clock->advance(1);
			$this->createPost('secret public ' . $index);
		}
		$this->createFilter('hide', ['public'], 'secret');

		// The configured scan budget is three source posts per request, so the
		// six hidden posts take several requests before the visible one.
		$pages = [];
		$query = ['limit' => '1'];
		for ($request = 0; $request < 10; ++$request) {
			$body = $this->request('GET', '/api/v1/timelines/public', $query)->decodedBody();
			$pages[] = $body;
			if (!$body['has_more']) {
				break;
			}
			$query = [
				'limit' => '1',
				'before' => $body['next_before'],
				'before_id' => $body['next_before_id'],
			];
		}

		self::assertGreaterThan(1, count($pages));
		$ids = [];
		foreach ($pages as $page) {
			$ids = array_merge($ids, array_column($page['posts'], 'id'));
		}
		self::assertSame([$visible], $ids);
	}

	public function testTenThousandHiddenEntriesStillPageThroughAtBoundedCost(): void
	{
		$posts = new InMemoryPostRepository();
		$remotePosts = new InMemoryRemotePostRepository();
		$following = new InMemoryFollowingRepository();
		$home = new InMemoryHomeTimelineRepository(
			$posts,
			$remotePosts,
			$following,
			new InMemoryBlockRepository(),
		);
		$timelines = new TimelineService($posts, $home);
		$filters = new FilterService(
			new InMemoryFilterRuleRepository(),
			$this->clock,
			new RandomIdGenerator(),
		);
		$filters->create(
			'alice',
			'Hiders',
			FilterAction::Hide,
			[FilterContext::Home],
			[new FilterKeyword('secret')],
		);
		$handler = new HomeTimelineHandler(
			$timelines,
			filters: $filters,
			pageBudget: new TimelinePageBudget(200, 200, 200),
		);

		$base = Time::parse('2026-11-11T00:00:00Z');
		$visibleId = null;
		for ($index = 0; $index < 10_000; ++$index) {
			$id = 'post-' . $index;
			$posts->insert(new Post(
				$id,
				'alice',
				$index === 0 ? 'ordinary post' : 'secret filler ' . $index,
				Visibility::Public,
				$base->modify('+' . $index . ' seconds'),
			));
			if ($index === 0) {
				$visibleId = $id;
			}
		}

		$seen = [];
		$requests = 0;
		$query = ['limit' => '20'];
		while (true) {
			++$requests;
			self::assertLessThanOrEqual(60, $requests, 'pagination did not stay bounded');
			$response = $handler->handle(new Request(
				method: 'GET',
				path: '/api/v1/timelines/home',
				query: $query,
				userId: 'alice',
				scopes: ['read'],
			));
			$body = $response->decodedBody();
			foreach ($body['posts'] as $post) {
				self::assertNotContains($post['id'], $seen, 'duplicate entry across pages');
				$seen[] = $post['id'];
			}
			if (!$body['has_more']) {
				break;
			}
			$query = [
				'limit' => '20',
				'before' => $body['next_before'],
				'before_id' => $body['next_before_id'],
			];
			self::assertNotNull($body['next_before_id'], 'continuation cursor missing');
		}

		// The single visible post is the oldest entry; every other row is
		// hidden, so exactly one request returns content and the rest are
		// bounded empty continuations.
		self::assertSame([$visibleId], $seen);
	}

	/**
	 * Follows the home cursor until the feed is exhausted.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function pageHome(int $limit): array
	{
		$pages = [];
		$query = ['limit' => (string) $limit];
		for ($request = 0; $request < 10; ++$request) {
			$body = $this->request('GET', '/api/v1/timelines/home', $query)->decodedBody();
			$pages[] = $body;
			if (!$body['has_more']) {
				break;
			}
			$query = [
				'limit' => (string) $limit,
				'before' => $body['next_before'],
				'before_id' => $body['next_before_id'],
			];
		}

		return $pages;
	}

	/**
	 * @param list<string> $contexts
	 */
	private function createFilter(string $action, array $contexts, string $keyword): void
	{
		$response = $this->request('POST', '/api/v1/filters', [], [
			'name' => 'Rule',
			'action' => $action,
			'contexts' => $contexts,
			'keywords' => [['text' => $keyword]],
		]);
		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
	}

	private function createPost(string $content): string
	{
		$response = $this->request('POST', '/api/v1/posts', [], [
			'content' => $content,
			'visibility' => 'public',
		]);
		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));

		return $response->decodedBody()['post']['id'];
	}

	/**
	 * @param array<string, string> $query
	 * @param array<string, mixed> $body
	 */
	private function request(string $method, string $path, array $query = [], array $body = []): Response
	{
		return $this->app->handle(new Request(
			method: $method,
			path: $path,
			query: $query,
			body: $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR),
			userId: 'alice',
			scopes: ['read', 'write'],
		));
	}
}
