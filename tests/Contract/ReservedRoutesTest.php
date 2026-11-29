<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Contract;

use AlohaSocial\Core\Contract\Routes;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Route-shadowing fixtures for the real manifest: federation and reserved
 * paths must never be swallowed by a parameterised route, and lookalike
 * paths must not resolve at all. See issue #197.
 */
final class ReservedRoutesTest extends TestCase
{
	private Router $router;

	protected function setUp(): void
	{
		$this->router = new Router(Routes::manifest());
	}

	/**
	 * @return iterable<string, array{string, string, string, array<string, string>}>
	 */
	public static function actorPaths(): iterable
	{
		yield 'actor document' => ['GET', '/@alice', 'actors.get', ['handle' => 'alice']];
		yield 'followers collection' => ['GET', '/@alice/followers', 'actors.followers', ['handle' => 'alice']];
		yield 'following collection' => ['GET', '/@alice/following', 'actors.following', ['handle' => 'alice']];
		yield 'featured collection' => ['GET', '/@alice/featured', 'actors.featured', ['handle' => 'alice']];
		yield 'media collections' => ['GET', '/@alice/collections', 'actors.collections', ['handle' => 'alice']];
		yield 'outbox' => ['GET', '/@alice/outbox', 'actors.outbox', ['handle' => 'alice']];
		yield 'percent-encoded handle' => [
			'GET',
			'/@alice%40social.example',
			'actors.get',
			['handle' => 'alice@social.example'],
		];
	}

	/** @param array<string, string> $parameters */
	#[DataProvider('actorPaths')]
	public function testActorPathsResolveToTheirHandlers(string $method, string $path, string $name, array $parameters): void
	{
		$match = $this->router->match($method, $path);

		self::assertSame($name, $match->route->name);
		self::assertSame($parameters, $match->parameters);
	}

	public function testInboxRoutesAreReserved(): void
	{
		self::assertSame('inbox', $this->router->match('POST', '/inbox')->route->name);
		self::assertSame('inbox.shared', $this->router->match('POST', '/inbox/shared')->route->name);
	}

	public function testInboxLookalikesDoNotResolve(): void
	{
		foreach (['/inboxes', '/inbox/extra', '/inbox/shared/extra'] as $path) {
			try {
				$this->router->match('POST', $path);
				self::fail($path . ' must not match a route.');
			} catch (HttpException $exception) {
				self::assertSame(404, $exception->status, $path);
			}
		}
	}

	public function testInboxWithAnotherMethodIs405NotShadowed(): void
	{
		try {
			$this->router->match('GET', '/inbox');
			self::fail('Expected a 405.');
		} catch (HttpException $exception) {
			self::assertSame(405, $exception->status);
			self::assertSame('POST', $exception->headers['Allow']);
		}
	}

	public function testActorHandleNamedInboxStillResolvesAsAnActor(): void
	{
		// "/@inbox" lives in the actor namespace; it must not collide with
		// the reserved "/inbox" inbox endpoint.
		$match = $this->router->match('GET', '/@inbox');

		self::assertSame('actors.get', $match->route->name);
		self::assertSame(['handle' => 'inbox'], $match->parameters);
	}

	public function testWellKnownWebfingerIsReserved(): void
	{
		$match = $this->router->match('GET', '/.well-known/webfinger');

		self::assertSame('webfinger', $match->route->name);
	}

	public function testUnknownWellKnownPathsAre404(): void
	{
		foreach (['/.well-known/nodeinfo', '/.well-known/webfinger/extra', '/.well-known'] as $path) {
			try {
				$this->router->match('GET', $path);
				self::fail($path . ' must not match a route.');
			} catch (HttpException $exception) {
				self::assertSame(404, $exception->status, $path);
			}
		}
	}

	public function testTrailingSlashIsToleratedOnReservedPaths(): void
	{
		self::assertSame('inbox', $this->router->match('POST', '/inbox/')->route->name);
		self::assertSame('actors.get', $this->router->match('GET', '/@alice/')->route->name);
	}

	public function testHealthzIsReserved(): void
	{
		self::assertSame('health', $this->router->match('GET', '/healthz')->route->name);
	}

	public function testXrpcPathsResolveAndUnknownOnesDoNot(): void
	{
		$match = $this->router->match('GET', '/xrpc/com.atproto.server.describeServer');
		self::assertSame('xrpc.server.describeServer', $match->route->name);

		try {
			$this->router->match('GET', '/xrpc/com.atproto.unknown.method');
			self::fail('Expected a 404.');
		} catch (HttpException $exception) {
			self::assertSame(404, $exception->status);
		}
	}

	public function testCoreApiRouteWinsOverMastodonCompatAlias(): void
	{
		// The compat alias generator skips method+path pairs the core already
		// serves, so /api/v1/timelines/public stays the native route.
		$match = $this->router->match('GET', '/api/v1/timelines/public');

		self::assertSame('timelines.public', $match->route->name);
	}

	public function testMastodonPrefixedRoutesResolveUnderTheirPrefix(): void
	{
		$match = $this->router->match('GET', '/api/mastodon/v1/instance');

		self::assertSame('mastodon.instance', $match->route->name);
	}

	public function testUnknownTopLevelPathIs404(): void
	{
		foreach (['/foo', '/@', '/inbox/../healthz'] as $path) {
			try {
				$this->router->match('GET', $path);
				self::fail($path . ' must not match a route.');
			} catch (HttpException $exception) {
				self::assertSame(404, $exception->status, $path);
			}
		}
	}
}
