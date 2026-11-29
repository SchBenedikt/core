<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Contract;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Contract\ParityInventory;
use AlohaSocial\Core\Contract\Routes;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function is_file;
use function json_decode;
use function sort;
use function str_starts_with;

/**
 * The parity baseline is a contract like the route manifest: it must cover
 * every route and every capability flag exactly once, and the committed
 * snapshot must match what the code generates today.
 *
 * Regenerate after an intentional change with:
 *
 *     ALOHASOCIAL_PARITY_UPDATE=1 vendor/bin/phpunit --filter ParityInventoryTest
 */
final class ParityInventoryTest extends TestCase
{
	private const UPDATE_ENV = 'ALOHASOCIAL_PARITY_UPDATE';

	private static function features(): array
	{
		return Application::inMemory()->capabilities->toArray()['features'];
	}

	private static function inventory(): array
	{
		return ParityInventory::toArray(Routes::manifest(), self::features());
	}

	public function testEveryManifestRouteIsClassifiedExactlyOnce(): void
	{
		$inventory = self::inventory();

		$classified = [];
		foreach ($inventory['capabilities'] as $capability) {
			foreach ($capability['core']['routes'] as $route) {
				$classified[] = $route['name'];
			}
		}

		$manifestNames = array_map(
			static fn ($route): string => $route->name,
			Routes::manifest()->routes(),
		);

		sort($classified);
		sort($manifestNames);

		self::assertSame(
			$manifestNames,
			$classified,
			'Every manifest route must be claimed by exactly one parity capability.',
		);
	}

	public function testEveryCapabilityFlagIsClassifiedExactlyOnce(): void
	{
		$inventory = self::inventory();

		$referenced = [];
		foreach ($inventory['capabilities'] as $capability) {
			foreach ($capability['core']['features'] as $feature) {
				self::assertNotContains(
					$feature,
					$referenced,
					'The capability flag ' . $feature . ' is classified twice.',
				);
				$referenced[] = $feature;
			}
		}

		sort($referenced);
		$manifestFeatures = array_keys(self::features());
		sort($manifestFeatures);

		self::assertSame(
			$manifestFeatures,
			$referenced,
			'Every CapabilityManifest flag must be classified by exactly one parity capability.',
		);
	}

	public function testDerivedCoreFieldsMatchTheManifest(): void
	{
		$inventory = self::inventory();
		$routesByName = [];
		foreach (Routes::manifest()->routes() as $route) {
			$routesByName[$route->name] = $route;
		}

		foreach ($inventory['capabilities'] as $capability) {
			$core = $capability['core'];
			$verbs = [];
			$scopes = [];
			$public = 0;
			$authenticated = 0;

			foreach ($core['routes'] as $row) {
				$route = $routesByName[$row['name']];
				self::assertSame($route->method, $row['method']);
				self::assertSame($route->path, $row['path']);
				self::assertSame($route->requiresAuth, $row['requires_auth']);
				self::assertSame($route->requiredScopes, $row['required_scopes']);

				$verbs[$route->method] = true;
				foreach ($route->requiredScopes as $scope) {
					$scopes[$scope] = true;
				}
				$route->requiresAuth ? $authenticated++ : $public++;
			}

			$expectedVerbs = array_keys($verbs);
			sort($expectedVerbs);
			self::assertSame($expectedVerbs, $core['verbs'], $capability['id'] . ' verbs drifted.');

			$expectedScopes = array_keys($scopes);
			sort($expectedScopes);
			self::assertSame($expectedScopes, $core['scopes'], $capability['id'] . ' scopes drifted.');

			$expectedAuth = $core['routes'] === []
				? 'none'
				: ($public === 0 ? 'authenticated' : ($authenticated === 0 ? 'public' : 'mixed'));
			self::assertSame($expectedAuth, $core['authentication'], $capability['id'] . ' auth drifted.');
		}
	}

	public function testCuratedEntriesAreWellFormed(): void
	{
		$inventory = self::inventory();
		$root = dirname(__DIR__, 2);

		$statuses = [
			'equivalent',
			'partial',
			'unsupported',
			'host-specific',
			'not-applicable',
		];
		$coreStatuses = ['equivalent', 'partial', 'unsupported'];

		$seen = [];
		foreach ($inventory['capabilities'] as $capability) {
			$id = $capability['id'];
			self::assertNotContains($id, $seen, 'Duplicate capability id: ' . $id);
			$seen[] = $id;

			self::assertContains($capability['core']['status'], $coreStatuses, $id);
			self::assertContains($capability['hosts']['nextcloud']['status'], $statuses, $id);
			self::assertContains($capability['hosts']['standalone']['status'], $statuses, $id);

			self::assertNotSame('', $capability['hosts']['nextcloud']['notes'], $id);
			self::assertNotSame('', $capability['hosts']['standalone']['notes'], $id);
			self::assertNotSame([], $capability['hosts']['nextcloud']['evidence'], $id);

			foreach (array_merge($capability['tests'], $capability['docs']) as $path) {
				self::assertFileExists(
					$root . '/' . $path,
					$capability['id'] . ' links a missing file: ' . $path,
				);
			}

			if ($capability['owner'] === 'host') {
				self::assertSame([], $capability['core']['routes'], $id . ' is host-owned but claims routes.');
				self::assertSame('unsupported', $capability['core']['status'], $id);
				self::assertTrue($capability['core']['intentional'], $id . ' must be marked intentional.');
			}
		}

		foreach ($inventory['exclusions'] as $exclusion) {
			self::assertNotSame('', $exclusion['id']);
			self::assertNotSame('', $exclusion['reason']);
			self::assertNotSame([], $exclusion['hosts']);
			foreach ($exclusion['evidence'] as $evidence) {
				self::assertStringContainsString('.md', $evidence);
			}
		}
	}

	public function testHostProvenanceIsPinned(): void
	{
		$provenance = self::inventory()['provenance'];

		foreach (['nextcloud', 'standalone'] as $host) {
			$entry = $provenance[$host];
			self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $entry['ref'], $host . ' ref must be a full commit SHA.');
			self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $entry['captured_at']);
			self::assertNotSame([], $entry['sources']);
			foreach ($entry['sources'] as $source) {
				self::assertStringStartsWith('https://github.com/', $source['url']);
			}
		}

		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $provenance['core']['route_manifest_sha256']);
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $provenance['core']['capability_manifest_sha256']);
	}

	public function testCommittedBaselineMatchesTheGeneratedInventory(): void
	{
		$path = dirname(__DIR__, 2) . '/' . ParityInventory::BASELINE_PATH;
		$generated = ParityInventory::toJson(Routes::manifest(), self::features()) . "\n";

		if (getenv(self::UPDATE_ENV) === '1') {
			file_put_contents($path, $generated);
			self::assertTrue(true, 'Baseline regenerated.');
			return;
		}

		self::assertFileExists($path, ParityInventory::BASELINE_PATH . ' is missing.');

		$committed = file_get_contents($path);
		self::assertIsString($committed);

		$committedData = json_decode($committed, true);
		self::assertIsArray($committedData, 'The baseline must be valid JSON.');
		self::assertSame(ParityInventory::FORMAT, $committedData['format']);

		self::assertSame(
			$generated,
			$committed,
			'Parity baseline is stale. Regenerate with ALOHASOCIAL_PARITY_UPDATE=1 '
			. 'vendor/bin/phpunit --filter ParityInventoryTest, review the diff, '
			. 'and commit the result.',
		);
	}
}
