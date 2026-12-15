<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Contract;

use AlohaSocial\Core\Contract\RouteParity;
use AlohaSocial\Core\Contract\Routes;
use PHPUnit\Framework\TestCase;

use function array_map;
use function dirname;
use function file_put_contents;
use function is_file;
use function json_decode;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/**
 * The route-syntax diff is a gate, not a report: the committed fixture
 * plus the live manifest must reproduce the expected intersection and
 * remainders exactly, so route drift on either side is visible.
 */
final class RouteParityTest extends TestCase
{
	public function testNormalizeUppercasesMethodAndTrimsPath(): void
	{
		self::assertSame('GET /api/v1/posts', RouteParity::normalize('get', ' /api/v1/posts '));
	}

	public function testDiffSeparatesVerbatimMappedAndRemainders(): void
	{
		$diff = RouteParity::diff(
			['GET /api/v1/posts', 'GET /api/mastodon/v1/instance', 'POST /api/v1/only-core'],
			['GET /api/v1/posts', 'GET /api/v1/instance', 'GET /api/v1/only-nextcloud'],
		);

		self::assertSame(['GET /api/v1/posts'], $diff['intersection']);
		self::assertSame(
			[['core' => 'GET /api/mastodon/v1/instance', 'nextcloud' => 'GET /api/v1/instance']],
			$diff['mapped'],
		);
		self::assertSame(['POST /api/v1/only-core'], $diff['core_only']);
		self::assertSame(['GET /api/v1/only-nextcloud'], $diff['nextcloud_only']);
	}

	public function testMappedMatchCountsEvenWhenNeutralTwinMatchedVerbatim(): void
	{
		// The Mastodon surface mirrors the neutral API: the same Nextcloud
		// route can be verbatim-matched by the neutral core route and
		// mapped-matched by the mastodon one. Both matches are reported.
		$diff = RouteParity::diff(
			['GET /api/v1/instance', 'GET /api/mastodon/v1/instance'],
			['GET /api/v1/instance'],
		);

		self::assertSame(['GET /api/v1/instance'], $diff['intersection']);
		self::assertSame(
			[['core' => 'GET /api/mastodon/v1/instance', 'nextcloud' => 'GET /api/v1/instance']],
			$diff['mapped'],
		);
		self::assertSame([], $diff['core_only']);
		self::assertSame([], $diff['nextcloud_only']);
	}

	public function testNextcloudCheckoutScanParsesAttributesAndRoutesFile(): void
	{
		$root = sys_get_temp_dir() . '/route-parity-' . uniqid();
		mkdir($root . '/lib/Controller', 0777, true);
		mkdir($root . '/appinfo', 0777, true);
		try {
			file_put_contents($root . '/lib/Controller/DemoController.php', <<<'PHP'
<?php
#[FrontpageRoute(verb: 'POST', url: '/api/v1/demo')]
#[FrontpageRoute(
    verb: 'GET',
    url: '/api/v1/demo/{id}',
)]
#[FrontpageRoute(url: '/implicit-get')]
class DemoController {}
PHP);
			file_put_contents($root . '/appinfo/routes.php', <<<'PHP'
<?php
return ['routes' => [
    ['name' => 'Demo#x', 'url' => '/from-routes-file'],
    ['name' => 'Demo#y', 'url' => '/from-routes-file-post', 'verb' => 'POST'],
]];
PHP);

			self::assertSame(
				[
					'GET /api/v1/demo/{id}',
					'GET /from-routes-file',
					'GET /implicit-get',
					'POST /api/v1/demo',
					'POST /from-routes-file-post',
				],
				RouteParity::nextcloudRoutesFromCheckout($root),
			);
		} finally {
			$this->removeTree($root);
		}
	}

	public function testBaselineFixtureMatchesManifest(): void
	{
		$path = dirname(__DIR__, 2) . '/' . RouteParity::BASELINE_PATH;
		self::assertFileExists($path);

		$baseline = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($baseline);
		self::assertSame(
			$baseline['expected'] ?? null,
			RouteParity::expected(
				RouteParity::coreRoutes(Routes::manifest()),
				$baseline['nextcloud_routes'],
			),
		);
	}

	private function removeTree(string $dir): void
	{
		foreach (array_map(static fn (string $file): string => $file, glob($dir . '/*') ?: []) as $entry) {
			if (is_dir($entry)) {
				$this->removeTree($entry);
			} else {
				unlink($entry);
			}
		}
		rmdir($dir);
	}
}
