<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/mastodon/v1/trends/tags` against the real kernel.
 *
 * The endpoint ranks hashtags over a bounded recent window and reports
 * per-day uses and distinct-author counts; only public posts contribute.
 */
final class MastodonTrendsTagsTest extends TestCase
{
	private MutableClock $clock;

	private Application $app;

	protected function setUp(): void
	{
		$this->clock = new MutableClock('2026-11-14T10:00:00Z');
		$this->app = Application::inMemory(clock: $this->clock, config: new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'mastodon.api' => 'true',
			],
		]));
	}

	public function testTrendsTagsRankPublicPostsWithDailyHistory(): void
	{
		$this->app->posts->create(new CreatePost('alice', 'hello #php'));
		$this->app->posts->create(new CreatePost('bob', 'hi #php #social'));
		$this->clock->advance(86_400);
		$this->app->posts->create(new CreatePost('alice', 'again #php'));
		$this->app->posts->create(new CreatePost('carol', 'quiet #social', Visibility::Followers));

		$response = $this->app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/trends/tags',
		));

		self::assertSame(200, $response->status);
		$tags = $response->decodedBody();
		self::assertSame(['php', 'social'], array_column($tags, 'name'));

		$php = $tags[0];
		self::assertSame('https://social.example/tags/php', $php['url']);
		self::assertSame(
			[
				['day' => '2026-11-14', 'uses' => 2, 'accounts' => 2],
				['day' => '2026-11-15', 'uses' => 1, 'accounts' => 1],
			],
			$php['history'],
		);
		self::assertSame(
			[['day' => '2026-11-14', 'uses' => 1, 'accounts' => 1]],
			$tags[1]['history'],
		);

		$limited = $this->app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/trends/tags',
			['limit' => '1'],
		));
		self::assertSame(['php'], array_column($limited->decodedBody(), 'name'));
	}
}
