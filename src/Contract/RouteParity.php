<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Contract;

use AlohaSocial\Core\Http\RouteManifest;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function array_keys;
use function count;
use function file_get_contents;
use function is_array;
use function is_file;
use function is_string;
use function json_encode;
use function preg_match;
use function sort;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function usort;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The route-syntax diff between this manifest and the Nextcloud Social
 * app (issue #174 follow-up, analysis F3/F6): one normalized
 * `VERB path` inventory per side, their verbatim intersection, the
 * intersection reachable only through the documented
 * `/api/mastodon/v1/` → `/api/v1/` prefix mapping, and both remainders.
 *
 * The Nextcloud side cannot be introspected from this repository, so
 * the committed baseline carries the inventoried Nextcloud routes as a
 * dated fixture (generated with `bin/route-parity --write-baseline`
 * against a checkout, with the ref recorded). `--check` recomputes the
 * diff from the fixture plus the live manifest: core-side route drift
 * fails the build, Nextcloud-side drift is visible the moment anyone
 * regenerates the fixture. Neither host's routes are hand-maintained
 * here — the core side is always derived from `Routes::manifest()`.
 */
final class RouteParity
{
	public const FORMAT = 'alohasocial.route-parity';

	public const VERSION = 1;

	public const BASELINE_PATH = 'docs/reference/route-parity.json';

	private const MASTODON_PREFIX = '/api/mastodon/v1/';

	private const MASTODON_MAPPED_PREFIX = '/api/v1/';

	public static function normalize(string $method, string $path): string
	{
		return strtoupper(trim($method)) . ' ' . trim($path);
	}

	/**
	 * @return list<string> sorted unique `VERB path` rows
	 */
	public static function coreRoutes(RouteManifest $manifest): array
	{
		$routes = [];
		foreach ($manifest->routes() as $route) {
			$routes[self::normalize($route->method, $route->path)] = true;
		}

		$list = array_keys($routes);
		sort($list, SORT_STRING);

		return $list;
	}

	/**
	 * Inventories a Nextcloud checkout: every `#[FrontpageRoute]`
	 * attribute under `lib/` plus the `appinfo/routes.php` entries that
	 * cannot be expressed as attributes.
	 *
	 * @return list<string> sorted unique `VERB path` rows
	 */
	public static function nextcloudRoutesFromCheckout(string $root): array
	{
		$routes = [];
		$lib = rtrim($root, '/') . '/lib';
		if (is_dir($lib)) {
			$files = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($lib, RecursiveDirectoryIterator::SKIP_DOTS),
			);
			foreach ($files as $file) {
				if (!$file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}
				$source = file_get_contents($file->getPathname());
				if ($source === false) {
					continue;
				}
				foreach (self::attributeRoutes($source) as $route) {
					$routes[$route] = true;
				}
			}
		}

		$routesFile = rtrim($root, '/') . '/appinfo/routes.php';
		if (is_file($routesFile)) {
			$data = include $routesFile;
			if (is_array($data) && is_array($data['routes'] ?? null)) {
				foreach ($data['routes'] as $entry) {
					if (!is_array($entry) || !is_string($entry['url'] ?? null)) {
						continue;
					}
					$verb = is_string($entry['verb'] ?? null) ? $entry['verb'] : 'GET';
					$routes[self::normalize($verb, $entry['url'])] = true;
				}
			}
		}

		$list = array_keys($routes);
		sort($list, SORT_STRING);

		return $list;
	}

	/**
	 * @param list<string> $coreRoutes normalized rows from {@see coreRoutes()}
	 * @param list<string> $nextcloudRoutes normalized rows from
	 *                                       {@see nextcloudRoutesFromCheckout()}
	 * @return array{intersection: list<string>, mapped: list<array{core: string, nextcloud: string}>, core_only: list<string>, nextcloud_only: list<string>}
	 */
	public static function diff(array $coreRoutes, array $nextcloudRoutes): array
	{
		$core = [];
		foreach ($coreRoutes as $route) {
			$core[$route] = true;
		}
		$nextcloud = [];
		foreach ($nextcloudRoutes as $route) {
			$nextcloud[$route] = true;
		}

		$intersection = [];
		$matchedNextcloud = [];
		$matchedCore = [];
		foreach (array_keys($core) as $route) {
			if (isset($nextcloud[$route])) {
				$intersection[] = $route;
				$matchedNextcloud[$route] = true;
				$matchedCore[$route] = true;
			}
		}

		// The Mastodon surface is counted the way the parity analysis
		// counted it: every core route under the mastodon prefix whose
		// /api/v1-mapped form exists on the Nextcloud side is a mapped
		// match, even when the neutral twin already matched that route
		// verbatim. Union coverage is what the remaining lists use.
		$mapped = [];
		foreach (array_keys($core) as $route) {
			$space = strpos($route, ' ');
			if ($space === false) {
				continue;
			}
			$method = substr($route, 0, $space);
			$path = substr($route, $space + 1);
			if (!str_starts_with($path, self::MASTODON_PREFIX)) {
				continue;
			}
			$counterpart = $method . ' ' . self::MASTODON_MAPPED_PREFIX . substr($path, strlen(self::MASTODON_PREFIX));
			if (isset($nextcloud[$counterpart])) {
				$mapped[] = ['core' => $route, 'nextcloud' => $counterpart];
				$matchedNextcloud[$counterpart] = true;
				$matchedCore[$route] = true;
			}
		}

		$coreOnly = [];
		foreach (array_keys($core) as $route) {
			if (!isset($matchedCore[$route])) {
				$coreOnly[] = $route;
			}
		}
		sort($coreOnly, SORT_STRING);
		sort($intersection, SORT_STRING);
		usort($mapped, static fn (array $a, array $b): int => strcmp($a['core'], $b['core']));

		$nextcloudOnly = [];
		foreach (array_keys($nextcloud) as $route) {
			if (!isset($matchedNextcloud[$route])) {
				$nextcloudOnly[] = $route;
			}
		}
		sort($nextcloudOnly, SORT_STRING);

		return [
			'intersection' => $intersection,
			'mapped' => $mapped,
			'core_only' => $coreOnly,
			'nextcloud_only' => $nextcloudOnly,
		];
	}

	/**
	 * The expected half of the baseline: everything `--check` can
	 * recompute from the fixture inventory plus the live manifest.
	 *
	 * @param list<string> $coreRoutes
	 * @param list<string> $nextcloudRoutes
	 * @return array<string, mixed>
	 */
	public static function expected(array $coreRoutes, array $nextcloudRoutes): array
	{
		$diff = self::diff($coreRoutes, $nextcloudRoutes);

		return [
			'core_count' => count($coreRoutes),
			'nextcloud_count' => count($nextcloudRoutes),
			'intersection_verbatim' => $diff['intersection'],
			'intersection_mapped' => $diff['mapped'],
			'core_only' => $diff['core_only'],
			'nextcloud_only' => $diff['nextcloud_only'],
		];
	}

	/**
	 * @param list<string> $coreRoutes
	 * @param list<string> $nextcloudRoutes
	 * @return array<string, mixed>
	 */
	public static function baseline(?string $nextcloudRef, array $coreRoutes, array $nextcloudRoutes): array
	{
		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'nextcloud_ref' => $nextcloudRef,
			'nextcloud_routes' => $nextcloudRoutes,
			'expected' => self::expected($coreRoutes, $nextcloudRoutes),
		];
	}

	/**
	 * @param array<string, mixed> $baseline
	 * @throws JsonException
	 */
	public static function toJson(array $baseline): string
	{
		return json_encode(
			$baseline,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
		);
	}

	/**
	 * Every `#[FrontpageRoute(...)]` attribute in one source file,
	 * including multi-line declarations.
	 *
	 * @return list<string>
	 */
	private static function attributeRoutes(string $source): array
	{
		$routes = [];
		$offset = 0;
		$needle = '#[FrontpageRoute(';
		while (($start = strpos($source, $needle, $offset)) !== false) {
			$open = $start + strlen($needle) - 1;
			$close = self::matchingParen($source, $open);
			if ($close === null) {
				break;
			}
			$inner = substr($source, $open + 1, $close - $open - 1);
			$offset = $close + 1;

			$verb = self::namedArgument($inner, 'verb');
			$url = self::namedArgument($inner, 'url');
			if ($verb === null || $url === null) {
				// Positional form: the first two quoted strings.
				if (preg_match_all("/'([^']*)'/", $inner, $matches) >= 2) {
					$verb ??= $matches[1][0];
					$url ??= $matches[1][1];
				}
			}
			if ($url === null || $url === '') {
				continue;
			}
			$routes[] = self::normalize($verb ?? 'GET', $url);
		}

		return $routes;
	}

	private static function namedArgument(string $inner, string $name): ?string
	{
		return preg_match('/\b' . $name . '\s*:\s*\'([^\']*)\'/', $inner, $matches) === 1
			? $matches[1]
			: null;
	}

	private static function matchingParen(string $source, int $open): ?int
	{
		$depth = 0;
		$quote = null;
		$length = strlen($source);
		for ($i = $open; $i < $length; $i++) {
			$char = $source[$i];
			if ($quote !== null) {
				if ($char === '\\') {
					$i++;
				} elseif ($char === $quote) {
					$quote = null;
				}
				continue;
			}
			if ($char === "'" || $char === '"') {
				$quote = $char;
			} elseif ($char === '(') {
				$depth++;
			} elseif ($char === ')') {
				$depth--;
				if ($depth === 0) {
					return $i;
				}
			}
		}

		return null;
	}
}
