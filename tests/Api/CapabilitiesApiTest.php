<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\Capabilities\CapabilityManifest;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/v1/capabilities` against the real kernel.
 *
 * The manifest is derived from the assembled services, so a feature that a
 * host never wired reports `not_configured` and a feature behind a config
 * flag reports `disabled` — the same conditions under which the matching
 * routes answer 503.
 */
final class CapabilitiesApiTest extends TestCase
{
	public function testReportsTheWiredFeaturesHonestly(): void
	{
		$app = Application::inMemory();

		self::assertInstanceOf(CapabilityManifest::class, $app->capabilities);

		$response = $app->handle(new Request(method: 'GET', path: '/api/v1/capabilities'));

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertIsArray($body);

		$capabilities = $body['capabilities'];
		self::assertIsArray($capabilities);
		self::assertSame(CapabilityManifest::VERSION, $capabilities['version']);

		$features = $capabilities['features'];
		self::assertIsArray($features);

		// Always-on local services.
		foreach (['posts', 'timelines', 'notifications', 'search', 'scheduled_posts', 'filters', 'pins', 'collections', 'boosts', 'reactions', 'emoji'] as $feature) {
			self::assertTrue($features[$feature]['enabled'], $feature . ' should be enabled.');
			self::assertNull($features[$feature]['reason'], $feature . ' should not carry a reason.');
		}

		// The in-memory assembly wires a blob store, so media is available.
		self::assertTrue($features['media']['enabled']);
		self::assertNull($features['media']['reason']);

		// Config-gated features stay off until the host enables them.
		foreach (['stories', 'recommendations', 'mastodon_api', 'atproto_publish', 'atproto_pds'] as $feature) {
			self::assertFalse($features[$feature]['enabled'], $feature . ' should be disabled.');
			self::assertSame(CapabilityManifest::REASON_DISABLED, $features[$feature]['reason'], $feature);
		}

		// Ports the in-memory assembly does not provide by default.
		foreach ([
			'discovery',
			'remote_media',
			'remote_threads',
			'outbox_backfill',
			'federation_inbox',
			'federation_actor',
			'federation_delivery',
			'federation_remote_actors',
			'translation',
			'atproto_feeds',
			'atproto_sync',
			'account_data',
			'account_moves',
		] as $feature) {
			self::assertFalse($features[$feature]['enabled'], $feature . ' should be unavailable.');
			self::assertSame(CapabilityManifest::REASON_NOT_CONFIGURED, $features[$feature]['reason'], $feature);
		}

		// An anonymous viewer gets the instance manifest and no scopes.
		self::assertFalse($body['viewer']['authenticated']);
		self::assertSame([], $body['viewer']['scopes']);
	}

	public function testConfigEnabledFeaturesReportEnabledWithoutAReason(): void
	{
		$app = Application::inMemory(
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'stories.enabled' => 'true',
					'recommendations.enabled' => 'true',
					'mastodon.api' => 'true',
				],
			]),
		);

		$response = $app->handle(new Request(method: 'GET', path: '/api/v1/capabilities'));

		self::assertSame(200, $response->status);
		$features = $response->decodedBody()['capabilities']['features'];

		foreach (['stories', 'recommendations', 'mastodon_api'] as $feature) {
			self::assertTrue($features[$feature]['enabled'], $feature . ' should be enabled.');
			self::assertNull($features[$feature]['reason'], $feature);
		}
	}

	public function testAtprotoPublishSeparatesDisabledFromNotConfigured(): void
	{
		// Enabled in config but the account resolver and publisher ports are
		// missing: the honest reason is `not_configured`, not `disabled`.
		$app = Application::inMemory(
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'atproto.publish' => 'true',
				],
			]),
			httpClient: new FakeHttpClient(),
		);

		$response = $app->handle(new Request(method: 'GET', path: '/api/v1/capabilities'));

		$feature = $response->decodedBody()['capabilities']['features']['atproto_publish'];
		self::assertFalse($feature['enabled']);
		self::assertSame(CapabilityManifest::REASON_NOT_CONFIGURED, $feature['reason']);
	}

	public function testTheViewerSectionEchoesAuthenticationAndScopes(): void
	{
		$app = Application::inMemory();

		$anonymous = $app->handle(new Request(method: 'GET', path: '/api/v1/capabilities'));
		self::assertFalse($anonymous->decodedBody()['viewer']['authenticated']);

		$signedIn = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/capabilities',
			userId: 'alice',
			scopes: ['read', 'write:media', '  '],
		));

		self::assertSame(200, $signedIn->status);
		$viewer = $signedIn->decodedBody()['viewer'];
		self::assertTrue($viewer['authenticated']);
		self::assertSame(['read', 'write:media'], $viewer['scopes']);
	}

	public function testTheManifestIsReachableWithoutAuthentication(): void
	{
		$route = \AlohaSocial\Core\Contract\Routes::manifest()->find('capabilities.get');

		self::assertNotNull($route);
		self::assertSame('GET', $route->method);
		self::assertSame('/api/v1/capabilities', $route->path);
		self::assertFalse($route->requiresAuth);
	}
}
