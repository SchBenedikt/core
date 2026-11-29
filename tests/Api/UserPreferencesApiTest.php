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
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function assert;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET|PUT /api/v1/preferences` and the `/api/v1/social/*` reading switches.
 *
 * The stored values are the reader's own choices: an unset media choice
 * follows the instance default, an unset posting default leaves the choice to
 * the account, and the count/AI switches are per-account privacy controls.
 * They never widen what the reader may see.
 */
final class UserPreferencesApiTest extends TestCase
{
	private Application $app;

	protected function setUp(): void
	{
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testPreferencesRequireAuthentication(): void
	{
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/preferences'))->status);
		self::assertSame(401, $this->app->handle(new Request(
			'PUT',
			'/api/v1/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: '{"expand_media":"show_all"}',
		))->status);
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/social/ai-content'))->status);
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/social/counts'))->status);
	}

	public function testPreferencesDefaultToFollowingTheInstanceAndTheAccount(): void
	{
		$body = $this->get('alice')->decodedBody()['preference'];

		self::assertNull($body['posting']['default_visibility']);
		self::assertNull($body['posting']['default_language']);
		self::assertFalse($body['posting']['default_sensitive']);
		self::assertSame('default', $body['reading']['expand_media']);
		self::assertSame('', $body['reading']['media_choice']);
		self::assertSame('default', $body['reading']['media_instance']);
		self::assertFalse($body['reading']['hide_ai']);
		// Counts are hidden unless the reader explicitly turns them on.
		self::assertTrue($body['reading']['hide_counts']);
	}

	public function testUpdatingPreferencesPersistsPerAccount(): void
	{
		$response = $this->put('alice', [
			'default_visibility' => 'followers',
			'default_language' => 'de',
			'default_sensitive' => true,
			'expand_media' => 'hide_all',
			'hide_ai' => true,
			'hide_counts' => false,
		]);

		self::assertSame(200, $response->status);
		$stored = $response->decodedBody()['preference'];
		self::assertSame('followers', $stored['posting']['default_visibility']);
		self::assertSame('de', $stored['posting']['default_language']);
		self::assertTrue($stored['posting']['default_sensitive']);
		self::assertSame('hide_all', $stored['reading']['expand_media']);
		self::assertSame('hide_all', $stored['reading']['media_choice']);
		self::assertTrue($stored['reading']['hide_ai']);
		self::assertFalse($stored['reading']['hide_counts']);

		$reread = $this->get('alice')->decodedBody()['preference'];
		self::assertSame('followers', $reread['posting']['default_visibility']);
		self::assertSame('hide_all', $reread['reading']['expand_media']);

		// Another reader keeps its own defaults.
		$other = $this->get('bob')->decodedBody()['preference'];
		self::assertNull($other['posting']['default_visibility']);
		self::assertSame('', $other['reading']['media_choice']);
		self::assertTrue($other['reading']['hide_counts']);
	}

	public function testAnEmptyMediaChoiceFollowsTheInstanceDefault(): void
	{
		$this->put('alice', ['expand_media' => 'show_all']);
		self::assertSame('show_all', $this->get('alice')->decodedBody()['preference']['reading']['media_choice']);

		// '' is not a fourth policy: it puts the account back to following the
		// instance, which is different from having chosen its current value.
		$this->put('alice', ['expand_media' => '']);
		$reading = $this->get('alice')->decodedBody()['preference']['reading'];
		self::assertSame('', $reading['media_choice']);
		self::assertSame('default', $reading['expand_media']);
		self::assertSame('default', $reading['media_instance']);
	}

	public function testTheInstanceMediaDefaultIsConfigurable(): void
	{
		$app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					UserPreferenceService::CONFIG_MEDIA_POLICY => 'hide_all',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice']),
		);

		$response = $app->handle(new Request('GET', '/api/v1/preferences', userId: 'alice'));
		$reading = $response->decodedBody()['preference']['reading'];
		self::assertSame('hide_all', $reading['media_instance']);
		self::assertSame('hide_all', $reading['expand_media']);
		self::assertSame('', $reading['media_choice']);

		// An explicit choice still wins over the instance default.
		$app->handle(new Request(
			'PUT',
			'/api/v1/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: '{"expand_media":"show_all"}',
			userId: 'alice',
		));
		$response = $app->handle(new Request('GET', '/api/v1/preferences', userId: 'alice'));
		self::assertSame('show_all', $response->decodedBody()['preference']['reading']['expand_media']);
	}

	public function testInvalidPreferenceValuesAreRejectedAndChangeNothing(): void
	{
		foreach ([
			['expand_media' => 'sometimes'],
			['default_visibility' => 'everyone'],
			['default_language' => 'not a language!'],
			['default_sensitive' => 'yes'],
			['hide_ai' => 1],
		] as $body) {
			$response = $this->put('alice', $body);
			self::assertSame(422, $response->status, json_encode($body, JSON_THROW_ON_ERROR));
		}

		$reading = $this->get('alice')->decodedBody()['preference']['reading'];
		self::assertSame('', $reading['media_choice']);
		self::assertFalse($reading['hide_ai']);
	}

	public function testPostingDefaultsAreHonouredByTheComposer(): void
	{
		$this->put('alice', [
			'default_visibility' => 'followers',
			'default_language' => 'de',
		]);

		$response = $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: '{"content":"stored defaults"}',
			userId: 'alice',
		));

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		$post = $response->decodedBody()['post'];
		self::assertSame('followers', $post['visibility']);
		self::assertSame('de', $post['language']);

		// An explicit value still wins over the stored default.
		$explicit = $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: '{"content":"explicit","visibility":"public","language":"en"}',
			userId: 'alice',
		));
		self::assertSame('public', $explicit->decodedBody()['post']['visibility']);
		self::assertSame('en', $explicit->decodedBody()['post']['language']);
	}

	public function testTheAiContentSwitchDefaultsOffAndPersists(): void
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/social/ai-content', userId: 'alice'));
		self::assertSame(200, $response->status);
		self::assertFalse($response->decodedBody()['hide']);

		$response = $this->patch('alice', '/api/v1/social/ai-content', ['hide' => true]);
		self::assertSame(200, $response->status);
		self::assertTrue($response->decodedBody()['hide']);

		$reread = $this->app->handle(new Request('GET', '/api/v1/social/ai-content', userId: 'alice'));
		self::assertTrue($reread->decodedBody()['hide']);

		// Another reader is unaffected.
		$other = $this->app->handle(new Request('GET', '/api/v1/social/ai-content', userId: 'bob'));
		self::assertFalse($other->decodedBody()['hide']);
	}

	public function testTheAiContentSwitchRejectsAnUnclearValue(): void
	{
		foreach ([[], ['hide' => 'maybe'], ['hide' => null]] as $body) {
			$response = $this->patch('alice', '/api/v1/social/ai-content', $body);
			self::assertSame(422, $response->status, json_encode($body, JSON_THROW_ON_ERROR));
		}

		$reread = $this->app->handle(new Request('GET', '/api/v1/social/ai-content', userId: 'alice'));
		self::assertFalse($reread->decodedBody()['hide']);
	}

	public function testTheCountsSwitchHidesByDefaultAndPersists(): void
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/social/counts', userId: 'alice'));
		self::assertSame(200, $response->status);
		self::assertTrue($response->decodedBody()['hide']);

		$response = $this->patch('alice', '/api/v1/social/counts', ['hide' => false]);
		self::assertSame(200, $response->status);
		self::assertFalse($response->decodedBody()['hide']);

		$reread = $this->app->handle(new Request('GET', '/api/v1/social/counts', userId: 'alice'));
		self::assertFalse($reread->decodedBody()['hide']);

		// Boolean spellings the compatibility clients send are accepted.
		$response = $this->patch('alice', '/api/v1/social/counts', ['hide' => 'on']);
		self::assertSame(200, $response->status);
		self::assertTrue($response->decodedBody()['hide']);
	}

	public function testTheCountsSwitchRejectsAnUnclearValue(): void
	{
		foreach ([[], ['hide' => 'maybe'], ['hide' => 2]] as $body) {
			$response = $this->patch('alice', '/api/v1/social/counts', $body);
			self::assertSame(422, $response->status, json_encode($body, JSON_THROW_ON_ERROR));
		}

		$reread = $this->app->handle(new Request('GET', '/api/v1/social/counts', userId: 'alice'));
		self::assertTrue($reread->decodedBody()['hide']);
	}

	private function get(string $userId): Response
	{
		return $this->app->handle(new Request('GET', '/api/v1/preferences', userId: $userId));
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function put(string $userId, array $body): Response
	{
		return $this->app->handle(new Request(
			'PUT',
			'/api/v1/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function patch(string $userId, string $path, array $body): Response
	{
		return $this->app->handle(new Request(
			'PATCH',
			$path,
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}
}
