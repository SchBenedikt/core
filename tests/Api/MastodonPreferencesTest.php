<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * `GET|PUT {mastodon.prefix}/preferences` — the Mastodon-shaped view of the
 * core's stored account preferences.
 *
 * The mapping is honest both ways: only fields the core can honour are
 * emitted, unsupported Mastodon keys stay absent, and a write through this
 * surface lands on the same stored values `/api/v1/preferences` edits.
 */
final class MastodonPreferencesTest extends TestCase
{
	private Application $app;

	protected function setUp(): void
	{
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'mastodon.api' => 'true',
			]]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testPreferencesRequireAuthentication(): void
	{
		self::assertSame(401, $this->get(null)->status);
		self::assertSame(401, $this->put(['publishing:default:privacy' => 'private'], null)->status);
	}

	public function testTheDefaultViewReportsOnlyTheHonestFields(): void
	{
		$response = $this->get('alice');

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();

		$keys = array_keys($body);
		sort($keys);
		self::assertSame([
			'publishing:default:language',
			'publishing:default:privacy',
			'publishing:default:sensitive',
			'reading:expand:media',
			'reading:hide:ai',
			'reading:hide:counts',
		], $keys);

		// An unset composer default is the historical public start; counts
		// stay hidden until the reader turns them on.
		self::assertSame('public', $body['publishing:default:privacy']);
		self::assertFalse($body['publishing:default:sensitive']);
		self::assertNull($body['publishing:default:language']);
		self::assertSame('default', $body['reading:expand:media']);
		self::assertFalse($body['reading:hide:ai']);
		self::assertTrue($body['reading:hide:counts']);
	}

	public function testAWriteRoundTripsThroughBothPreferenceSurfaces(): void
	{
		$response = $this->put([
			'publishing:default:privacy' => 'private',
			'publishing:default:sensitive' => true,
			'publishing:default:language' => 'de',
			'reading:expand:media' => 'hide',
			'reading:hide:ai' => true,
			'reading:hide:counts' => false,
		]);

		self::assertSame(200, $response->status, $response->body);
		$view = $response->decodedBody();
		self::assertSame('private', $view['publishing:default:privacy']);
		self::assertTrue($view['publishing:default:sensitive']);
		self::assertSame('de', $view['publishing:default:language']);
		// Mastodon's `hide` is the core's `hide_all`.
		self::assertSame('hide', $view['reading:expand:media']);
		self::assertTrue($view['reading:hide:ai']);
		self::assertFalse($view['reading:hide:counts']);

		// The same stored values the native surface edits.
		$native = $this->app->handle(new Request('GET', '/api/v1/preferences', userId: 'alice'))
			->decodedBody()['preference'];
		self::assertSame('followers', $native['posting']['default_visibility']);
		self::assertTrue($native['posting']['default_sensitive']);
		self::assertSame('de', $native['posting']['default_language']);
		self::assertSame('hide_all', $native['reading']['expand_media']);
		self::assertSame('hide_all', $native['reading']['media_choice']);
		self::assertTrue($native['reading']['hide_ai']);
		self::assertFalse($native['reading']['hide_counts']);

		// And a native write is visible through the Mastodon view.
		$this->app->handle(new Request(
			'PUT',
			'/api/v1/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: '{"default_visibility":"direct","expand_media":"show_all","hide_counts":true}',
			userId: 'alice',
		));
		$reread = $this->get('alice')->decodedBody();
		self::assertSame('direct', $reread['publishing:default:privacy']);
		self::assertSame('show_all', $reread['reading:expand:media']);
		self::assertTrue($reread['reading:hide:counts']);

		// Another reader keeps its own defaults.
		$other = $this->get('bob')->decodedBody();
		self::assertSame('public', $other['publishing:default:privacy']);
		self::assertTrue($other['reading:hide:counts']);
	}

	public function testEveryMastodonPrivacySpellingMapsHonestly(): void
	{
		foreach ([
			'public' => 'public',
			'unlisted' => 'unlisted',
			'private' => 'followers',
			'direct' => 'direct',
		] as $mastodon => $core) {
			$response = $this->put(['publishing:default:privacy' => $mastodon]);
			self::assertSame(200, $response->status, $mastodon);
			self::assertSame($mastodon, $response->decodedBody()['publishing:default:privacy']);

			$native = $this->app->handle(new Request('GET', '/api/v1/preferences', userId: 'alice'))
				->decodedBody()['preference'];
			self::assertSame($core, $native['posting']['default_visibility'], $mastodon);
		}
	}

	public function testInvalidValuesAnswer422AndChangeNothing(): void
	{
		foreach ([
			['publishing:default:privacy' => 'bogus'],
			['publishing:default:privacy' => 1],
			['publishing:default:sensitive' => 'maybe'],
			['publishing:default:sensitive' => 2],
			['publishing:default:language' => 42],
			['reading:expand:media' => 'sometimes'],
			['reading:expand:media' => 'SHOW_ALL'],
			['reading:hide:ai' => 'perhaps'],
			['reading:hide:counts' => null],
		] as $body) {
			$response = $this->put($body);
			self::assertSame(422, $response->status, json_encode($body, JSON_THROW_ON_ERROR));
			self::assertSame(
				'validation_failed',
				$response->decodedBody()['error']['code'] ?? null,
				json_encode($body, JSON_THROW_ON_ERROR),
			);
		}

		$view = $this->get('alice')->decodedBody();
		self::assertSame('public', $view['publishing:default:privacy']);
		self::assertSame('default', $view['reading:expand:media']);
		self::assertTrue($view['reading:hide:counts']);
	}

	public function testUnknownKeysAreIgnoredAndAnEmptyBodyIsAccepted(): void
	{
		$response = $this->put([
			'notifications:groups' => [],
			'reading:expand:media' => 'show_all',
		]);

		self::assertSame(200, $response->status, $response->body);
		self::assertSame('show_all', $response->decodedBody()['reading:expand:media']);

		$empty = $this->put([]);
		self::assertSame(200, $empty->status);
		self::assertSame('show_all', $empty->decodedBody()['reading:expand:media']);
	}

	public function testAListBodyIsRejected(): void
	{
		$response = $this->app->handle(new Request(
			method: 'PUT',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: '["publishing:default:privacy"]',
			userId: 'alice',
			scopes: ['write:accounts'],
		));

		self::assertSame(422, $response->status);
		self::assertSame('validation_failed', $response->decodedBody()['error']['code']);
	}

	public function testScopesAreEnforced(): void
	{
		$readOnly = $this->get('alice', ['write:accounts']);
		self::assertSame(403, $readOnly->status);
		self::assertSame('insufficient_scope', $readOnly->decodedBody()['error']['code']);

		$writeOnly = $this->put(['publishing:default:privacy' => 'private'], 'alice', ['read:accounts']);
		self::assertSame(403, $writeOnly->status);
		self::assertSame('insufficient_scope', $writeOnly->decodedBody()['error']['code']);

		// The parent scopes Mastodon clients still send cover the granular ones.
		self::assertSame(200, $this->get('alice', ['read'])->status);
		self::assertSame(200, $this->put(['publishing:default:privacy' => 'public'], 'alice', ['write'])->status);
	}

	/**
	 * @param list<string> $scopes
	 */
	private function get(?string $userId = 'alice', array $scopes = ['read:accounts']): Response
	{
		return $this->app->handle(new Request(
			method: 'GET',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/preferences',
			userId: $userId,
			scopes: $scopes,
		));
	}

	/**
	 * @param array<string, mixed> $body
	 * @param list<string>         $scopes
	 */
	private function put(array $body, ?string $userId = 'alice', array $scopes = ['write:accounts']): Response
	{
		return $this->app->handle(new Request(
			method: 'PUT',
			path: MastodonApiConfig::DEFAULT_PREFIX . '/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
			scopes: $scopes,
		));
	}
}
