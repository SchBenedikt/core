<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Discovery\DiscoverableAccount;
use AlohaSocial\Core\Domain\Discovery\InMemoryDiscoverableAccountSource;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/v1/directory`, `GET /api/v1/suggestions` and
 * `DELETE /api/v1/suggestions/{id}` against the real kernel.
 *
 * The host's discoverable-account source is the only account pool; the
 * core layers the per-reader exclusions and the persisted dismissal on
 * top, in the source's order.
 */
final class DiscoveryApiTest extends TestCase
{
	private Application $app;

	private MutableClock $clock;

	protected function setUp(): void
	{
		$this->clock = new MutableClock();

		$mutes = new InMemoryMuteRepository();
		$mutes->save(new Mute('alice', 'dave', false, $this->clock->now()));

		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave', 'erin']),
			discoverableAccounts: new InMemoryDiscoverableAccountSource([
				new DiscoverableAccount('bob', 'Active this week'),
				'alice',
				'carol',
				'dave',
				'erin',
				'frank',
			]),
			muteRepository: $mutes,
		);
	}

	public function testDirectoryIsPublicBoundedAndOmitsUnknownAccounts(): void
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/directory'));

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		// 'frank' is not a local account, so it never reaches the page.
		self::assertSame(
			['bob', 'alice', 'carol', 'dave', 'erin'],
			array_column($body['accounts'], 'id'),
		);
		self::assertSame(6, $body['total']);

		$limited = $this->app->handle(new Request('GET', '/api/v1/directory', [
			'limit' => '2',
			'offset' => '1',
		]));
		self::assertSame(['alice', 'carol'], array_column($limited->decodedBody()['accounts'], 'id'));
	}

	public function testDirectoryIsEmptyWithoutALocalActorDirectory(): void
	{
		$app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			discoverableAccounts: new InMemoryDiscoverableAccountSource(['bob']),
		);

		$response = $app->handle(new Request('GET', '/api/v1/directory'));

		self::assertSame(200, $response->status);
		self::assertSame(['accounts' => [], 'total' => 0], $response->decodedBody());
	}

	public function testSuggestionsRequireAuthentication(): void
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/suggestions'));

		self::assertSame(401, $response->status);
	}

	public function testSuggestionsExcludeTheReaderFollowsBlocksMutesAndUnknowns(): void
	{
		// alice follows carol and blocks erin; dave is muted in setUp.
		$this->app->handle(new Request('POST', '/api/v1/accounts/carol/follow', userId: 'alice'));
		$this->app->handle(new Request('POST', '/api/v1/blocks', userId: 'alice', body: '{"actor":"https://social.example/@erin"}'));

		$response = $this->app->handle(new Request('GET', '/api/v1/suggestions', userId: 'alice'));

		self::assertSame(200, $response->status);
		$suggestions = $response->decodedBody()['suggestions'];
		// alice(self), carol(followed), dave(muted) and erin(blocked) are
		// out, and 'frank' is not a local account: only bob remains, with
		// the host-provided reason on the entry.
		self::assertSame(
			['bob'],
			array_column(array_column($suggestions, 'account'), 'id'),
		);
		self::assertSame('Active this week', $suggestions[0]['reason']);
	}

	public function testDismissalIsPermanentPerReaderAndIdempotent(): void
	{
		$first = $this->app->handle(new Request('DELETE', '/api/v1/suggestions/bob', userId: 'alice'));
		self::assertSame(200, $first->status);
		self::assertSame(['dismissed' => true], $first->decodedBody());

		// Dismissing again, or an account never suggested, still succeeds.
		self::assertSame(200, $this->app->handle(new Request('DELETE', '/api/v1/suggestions/bob', userId: 'alice'))->status);
		self::assertSame(200, $this->app->handle(new Request('DELETE', '/api/v1/suggestions/nobody', userId: 'alice'))->status);

		$alice = $this->app->handle(new Request('GET', '/api/v1/suggestions', userId: 'alice'));
		self::assertNotContains('bob', array_column(array_column($alice->decodedBody()['suggestions'], 'account'), 'id'));

		// The dismissal is private to its reader: bob still sees himself out
		// (self-exclusion) but carol is unaffected for other readers.
		$carol = $this->app->handle(new Request('GET', '/api/v1/suggestions', userId: 'carol'));
		self::assertContains('bob', array_column(array_column($carol->decodedBody()['suggestions'], 'account'), 'id'));

		// The directory is not filtered by dismissals.
		$directory = $this->app->handle(new Request('GET', '/api/v1/directory'));
		self::assertContains('bob', array_column($directory->decodedBody()['accounts'], 'id'));
	}

	public function testDismissalRejectsAnInvalidId(): void
	{
		$response = $this->app->handle(new Request('DELETE', '/api/v1/suggestions/%20', userId: 'alice'));

		self::assertSame(422, $response->status);
	}
}
