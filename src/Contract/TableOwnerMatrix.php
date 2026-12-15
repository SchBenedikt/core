<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Contract;

use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function array_keys;
use function file_get_contents;
use function in_array;
use function json_encode;
use function preg_match_all;
use function sort;
use function str_ends_with;
use function str_starts_with;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The table-owner matrix (analysis F2/F6): every table this core
 * creates, who owns it, and whether Nextcloud Social has a same-named
 * table a future cutover would have to reconcile. A signed matrix is
 * the precondition for any "no silent drop" cutover claim, so it is a
 * gate, not documentation: a new core schema table without a matrix
 * entry — or a changed shared-name classification — fails the build.
 *
 * The core side is derived by scanning the schema classes under `src/`
 * for their table-name constants; the Nextcloud side is a dated
 * fixture inventoried from a checkout with
 * `bin/table-owner-matrix --write-baseline`, exactly like the route
 * parity fixture. Ownership vocabulary per core table:
 *
 * - `core`    — created and owned by the core schema (both hosts).
 * - `shared-name` — the Nextcloud app has a table with the same name;
 *   column-level reconciliation is a cutover task, not assumed equal.
 */
final class TableOwnerMatrix
{
	public const FORMAT = 'alohasocial.table-owner-matrix';

	public const VERSION = 1;

	public const BASELINE_PATH = 'docs/reference/table-owner-matrix.json';

	private const TABLE_PATTERN = "/const\\s+[A-Z0-9_]*TABLE[A-Z0-9_]*\\s*=\\s*'(social_[a-z0-9_]+)'/";

	/**
	 * Every `social_*` table named by a schema constant under `src/`.
	 *
	 * @return list<string> sorted unique table names
	 */
	public static function coreTables(string $srcDir): array
	{
		$tables = [];
		foreach (self::phpFiles($srcDir) as $file) {
			if (!str_ends_with($file, 'Schema.php')) {
				continue;
			}
			$source = file_get_contents($file);
			if ($source === false) {
				continue;
			}
			foreach (self::tableConstants($source) as $table) {
				$tables[$table] = true;
			}
		}

		$list = array_keys($tables);
		sort($list, SORT_STRING);

		return $list;
	}

	/**
	 * Every `social_*` table named by a `TABLE_*` constant in a
	 * Nextcloud checkout.
	 *
	 * @return list<string> sorted unique table names
	 */
	public static function nextcloudTablesFromCheckout(string $root): array
	{
		$tables = [];
		$lib = rtrim($root, '/') . '/lib';
		foreach (self::phpFiles($lib) as $file) {
			$source = file_get_contents($file);
			if ($source === false) {
				continue;
			}
			foreach (self::tableConstants($source) as $table) {
				$tables[$table] = true;
			}
		}

		$list = array_keys($tables);
		sort($list, SORT_STRING);

		return $list;
	}

	/**
	 * The expected half of the baseline: everything `--check` can
	 * recompute from the fixture inventory plus the live src scan.
	 *
	 * @param list<string> $coreTables
	 * @param list<string> $nextcloudTables
	 * @return array<string, mixed>
	 */
	public static function expected(array $coreTables, array $nextcloudTables): array
	{
		$nextcloud = [];
		foreach ($nextcloudTables as $table) {
			$nextcloud[$table] = true;
		}

		$tables = [];
		$shared = [];
		$coreOnly = [];
		foreach ($coreTables as $table) {
			$isShared = isset($nextcloud[$table]);
			$tables[$table] = [
				'owner' => $isShared ? 'shared-name' : 'core',
				'nextcloud_table' => $isShared ? $table : null,
			];
			if ($isShared) {
				$shared[] = $table;
			} else {
				$coreOnly[] = $table;
			}
		}

		$nextcloudOnly = [];
		foreach ($nextcloudTables as $table) {
			if (!in_array($table, $coreTables, true)) {
				$nextcloudOnly[] = $table;
			}
		}
		sort($nextcloudOnly, SORT_STRING);

		return [
			'core_count' => count($coreTables),
			'nextcloud_count' => count($nextcloudTables),
			'shared_names' => $shared,
			'core_only' => $coreOnly,
			'nextcloud_only' => $nextcloudOnly,
			'tables' => $tables,
		];
	}

	/**
	 * @param list<string> $coreTables
	 * @param list<string> $nextcloudTables
	 * @return array<string, mixed>
	 */
	public static function baseline(?string $nextcloudRef, array $coreTables, array $nextcloudTables): array
	{
		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'nextcloud_ref' => $nextcloudRef,
			'nextcloud_tables' => $nextcloudTables,
			'expected' => self::expected($coreTables, $nextcloudTables),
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
	 * @return list<string>
	 */
	private static function tableConstants(string $source): array
	{
		if (preg_match_all(self::TABLE_PATTERN, $source, $matches) < 1) {
			return [];
		}

		return $matches[1];
	}

	/**
	 * @return list<string>
	 */
	private static function phpFiles(string $dir): array
	{
		if (!is_dir($dir)) {
			return [];
		}

		$files = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file->isFile() && $file->getExtension() === 'php') {
				$files[] = $file->getPathname();
			}
		}
		sort($files, SORT_STRING);

		return $files;
	}
}
