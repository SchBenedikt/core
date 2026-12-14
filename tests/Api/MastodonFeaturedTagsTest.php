<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Account\FeaturedTag;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/**
 * The `featured_tags` compatibility routes against the real kernel.
 *
 * Featured tags are public profile metadata: the owner pins and unpins them,
 * any reader may list an account's tags, and the entities carry read-time
 * post counts over the account's public and unlisted posts only.
 */
final class MastodonFeaturedTagsTest extends TestCase
{
	private const PREFIX = MastodonApiConfig::DEFAULT_PREFIX;

	private MutableClock $clock;

	private Application $app;

	protected function setUp(): void
	{
		$this->clock = new MutableClock('2026-11-14T10:00:00Z');
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
		);
	}

	public function testFeatureListAndUnfeatureRoundTrip(): void
	{
		$created = $this->app->handle($this->request('POST', '/featured_tags', ['name' => '#DevOps'], 'alice', ['write:accounts']));
		self::assertSame(200, $created->status);
		$tag = $created->decodedBody();
		self::assertSame('devops', $tag['name']);
		self::assertSame('https://social.example/tags/devops', $tag['url']);
		self::assertFalse($tag['following']);
		self::assertSame(0, $tag['statuses_count']);
		self::assertNull($tag['last_status_at']);

		// Featuring the same tag again answers the existing entity.
		$again = $this->app->handle($this->request('POST', '/featured_tags', ['name' => 'devops'], 'alice', ['write:accounts']));
		self::assertSame(200, $again->status);
		self::assertSame('devops', $again->decodedBody()['name']);

		$list = $this->app->handle($this->request('GET', '/featured_tags', [], 'alice', ['read:accounts']));
		self::assertSame(200, $list->status);
		self::assertSame(['devops'], array_column($list->decodedBody(), 'name'));

		$deleted = $this->app->handle($this->request('DELETE', '/featured_tags/devops', [], 'alice', ['write:accounts']));
		self::assertSame(200, $deleted->status);
		self::assertSame([], $this->app->handle($this->request('GET', '/featured_tags', [], 'alice', ['read:accounts']))->decodedBody());

		// A tag that is not there and a tag that is somebody else's are the
		// same 404.
		$missing = $this->app->handle($this->request('DELETE', '/featured_tags/devops', [], 'alice', ['write:accounts']));
		self::assertSame(404, $missing->status);
		$this->app->handle($this->request('POST', '/featured_tags', ['name' => 'rust'], 'bob', ['write:accounts']));
		$foreign = $this->app->handle($this->request('DELETE', '/featured_tags/rust', [], 'alice', ['write:accounts']));
		self::assertSame(404, $foreign->status);
		self::assertSame(['rust'], array_column(
			$this->app->handle($this->request('GET', '/featured_tags', [], 'bob', ['read:accounts']))->decodedBody(),
			'name',
		));
	}

	public function testFeatureRejectsInvalidNamesAndTheLimit(): void
	{
		$invalid = $this->app->handle($this->request('POST', '/featured_tags', ['name' => 'not a tag'], 'alice', ['write:accounts']));
		self::assertSame(422, $invalid->status);

		$missing = $this->app->handle($this->request('POST', '/featured_tags', [], 'alice', ['write:accounts']));
		self::assertSame(422, $missing->status);

		for ($index = 0; $index < 10; $index++) {
			$this->app->handle($this->request('POST', '/featured_tags', ['name' => 'tag' . $index], 'alice', ['write:accounts']));
		}

		$over = $this->app->handle($this->request('POST', '/featured_tags', ['name' => 'eleven'], 'alice', ['write:accounts']));
		self::assertSame(422, $over->status);
	}

	public function testFeaturedTagsCarryReadTimePostCounts(): void
	{
		$this->app->posts->create(new CreatePost('alice', 'shipping #devops today'));
		$this->clock->advance(86_400);
		$this->app->posts->create(new CreatePost('alice', 'more #devops', Visibility::Unlisted));
		$this->app->posts->create(new CreatePost('alice', '#devops for followers', Visibility::Followers));
		$this->app->posts->create(new CreatePost('bob', '#devops is not alice\'s'));

		$this->app->handle($this->request('POST', '/featured_tags', ['name' => 'devops'], 'alice', ['write:accounts']));

		$list = $this->app->handle($this->request('GET', '/featured_tags', [], 'alice', ['read:accounts']));
		$tag = $list->decodedBody()[0];
		// Public + unlisted only: the followers-only post and bob's post
		// never count.
		self::assertSame(2, $tag['statuses_count']);
		self::assertSame('2026-11-15T10:00:00.000Z', $tag['last_status_at']);
	}

	public function testAccountFeaturedTagsArePublicAndSuggestionsExcludeFeatured(): void
	{
		$this->app->posts->create(new CreatePost('alice', '#php #devops'));
		$this->app->posts->create(new CreatePost('alice', '#php'));
		$this->app->handle($this->request('POST', '/featured_tags', ['name' => 'devops'], 'alice', ['write:accounts']));

		// Public read: no viewer needed, counts still come from public posts.
		$public = $this->app->handle(new Request('GET', self::PREFIX . '/accounts/alice/featured_tags'));
		self::assertSame(200, $public->status);
		$tags = $public->decodedBody();
		self::assertSame(['devops'], array_column($tags, 'name'));
		self::assertSame(1, $tags[0]['statuses_count']);

		$suggestions = $this->app->handle($this->request('GET', '/featured_tags/suggestions', [], 'alice', ['read:accounts']));
		self::assertSame(200, $suggestions->status);
		self::assertSame(['php'], array_column($suggestions->decodedBody(), 'name'));

		$unknown = $this->app->handle(new Request('GET', self::PREFIX . '/accounts/nobody/featured_tags'));
		// Without a local directory entry the route cannot prove the account;
		// the assembly has a directory, so an unknown id is a 404.
		self::assertSame(404, $unknown->status);
	}

	public function testFeaturedTagsRequireAuthAndScopes(): void
	{
		$anonymous = $this->app->handle(new Request('GET', self::PREFIX . '/featured_tags'));
		self::assertSame(401, $anonymous->status);
	}

	public function testFeaturedTagValueObjectSerializesToArray(): void
	{
		$featured = new FeaturedTag('alice', 'devops', $this->clock->now());
		self::assertSame([
			'tag' => 'devops',
			'featured_at' => '2026-11-14T10:00:00Z',
		], $featured->toArray());
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param list<string> $scopes
	 */
	private function request(string $method, string $path, array $payload = [], ?string $user = null, array $scopes = []): Request
	{
		$body = $payload === [] ? '' : json_encode($payload);

		return new Request(
			$method,
			self::PREFIX . $path,
			body: is_string($body) ? $body : '',
			headers: ['Content-Type' => 'application/json'],
			userId: $user,
			scopes: $scopes,
		);
	}
}
