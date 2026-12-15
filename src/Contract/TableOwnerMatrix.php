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

use function array_diff;
use function array_intersect;
use function array_keys;
use function array_values;
use function count;
use function file_get_contents;
use function in_array;
use function json_encode;
use function ksort;
use function ltrim;
use function method_exists;
use function preg_match;
use function preg_match_all;
use function sort;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function trim;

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
	 * @param array<string, list<string>> $coreColumns inventoried columns per shared table (core side, live scan)
	 * @param array<string, list<string>> $nextcloudColumns inventoried columns per shared table (Nextcloud fixture)
	 * @return array<string, mixed>
	 */
	public static function expected(array $coreTables, array $nextcloudTables, array $coreColumns = [], array $nextcloudColumns = []): array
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

		$sharedColumns = [];
		foreach ($shared as $table) {
			$core = $coreColumns[$table] ?? [];
			$nextcloudCols = $nextcloudColumns[$table] ?? [];
			$sharedColumns[$table] = [
				'core' => $core,
				'nextcloud' => $nextcloudCols,
				'only_core' => array_values(array_diff($core, $nextcloudCols)),
				'only_nextcloud' => array_values(array_diff($nextcloudCols, $core)),
			];
		}

		return [
			'core_count' => count($coreTables),
			'nextcloud_count' => count($nextcloudTables),
			'shared_names' => $shared,
			'core_only' => $coreOnly,
			'nextcloud_only' => $nextcloudOnly,
			'shared_columns' => $sharedColumns,
			'tables' => $tables,
		];
	}

	/**
	 * @param list<string> $coreTables
	 * @param list<string> $nextcloudTables
	 * @param array<string, list<string>> $coreColumns
	 * @param array<string, list<string>> $nextcloudColumns
	 * @return array<string, mixed>
	 */
	public static function baseline(?string $nextcloudRef, array $coreTables, array $nextcloudTables, array $coreColumns = [], array $nextcloudColumns = []): array
	{
		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'nextcloud_ref' => $nextcloudRef,
			'nextcloud_tables' => $nextcloudTables,
			'nextcloud_columns' => $nextcloudColumns,
			'expected' => self::expected($coreTables, $nextcloudTables, $coreColumns, $nextcloudColumns),
		];
	}

	/**
	 * Primary-key and index clauses that are not columns.
	 */
	private const NON_COLUMN_FIRST_WORDS = [
		'primary', 'key', 'index', 'unique', 'constraint', 'foreign', 'check', 'exclude',
	];

	/**
	 * The columns of the given tables as this core's schema classes
	 * declare them: each `*Schema.php` class's `statements()` is
	 * executed and its CREATE TABLE bodies parsed. Only tables named in
	 * $tables are returned.
	 *
	 * @param list<string> $tables
	 * @return array<string, list<string>> table => sorted column names
	 */
	public static function coreColumns(string $srcDir, array $tables): array
	{
		$wanted = [];
		foreach ($tables as $table) {
			$wanted[$table] = true;
		}

		$columns = [];
		foreach (self::phpFiles($srcDir) as $file) {
			if (!str_ends_with($file, 'Schema.php')) {
				continue;
			}
			$source = file_get_contents($file);
			if ($source === false) {
				continue;
			}
			$ownTables = array_intersect($tables, self::tableConstants($source));
			if ($ownTables === []) {
				continue;
			}
			$class = self::classNameOf($source);
			if ($class === null || !method_exists($class, 'statements')) {
				continue;
			}
			foreach (self::parseCreateTableColumns($class::statements()) as $table => $cols) {
				if (isset($wanted[$table])) {
					$columns[$table] = $cols;
				}
			}
		}
		ksort($columns, SORT_STRING);

		return $columns;
	}

	/**
	 * The columns of the given tables as a Nextcloud checkout declares
	 * them across all of its migrations: `createTable`/`getTable`
	 * variable assignments are tracked per file and every literal
	 * `addColumn('name', ...)` on a tracked variable is collected.
	 * Columns added through computed names (loops over variables) are
	 * not inventoried — the baseline generator asserts every requested
	 * table produced at least one column so a parser blind spot fails
	 * loudly instead of silently emptying a table.
	 *
	 * @param list<string> $tables
	 * @return array<string, list<string>> table => sorted column names
	 */
	public static function nextcloudColumnsFromCheckout(string $root, array $tables): array
	{
		$wanted = [];
		foreach ($tables as $table) {
			$wanted[$table] = true;
		}

		$columns = [];
		$migrationsDir = rtrim($root, '/') . '/lib/Migration';
		foreach (self::phpFiles($migrationsDir) as $file) {
			$source = file_get_contents($file);
			if ($source === false) {
				continue;
			}
			$bound = [];
			if (preg_match_all('/\$(\w+)\s*=\s*\$schema->(?:createTable|getTable)\(\'([^\']+)\'\)|\$(\w+)->addColumn\(\'([^\']+)\'/', $source, $matches, PREG_SET_ORDER) < 1) {
				continue;
			}
			foreach ($matches as $match) {
				if (($match[2] ?? '') !== '') {
					$bound[$match[1]] = $match[2];
					continue;
				}
				$tableName = $bound[$match[3]] ?? null;
				if ($tableName !== null && isset($wanted[$tableName])) {
					$columns[$tableName][$match[4]] = true;
				}
			}
		}

		$result = [];
		foreach ($columns as $table => $set) {
			$list = array_keys($set);
			sort($list, SORT_STRING);
			$result[$table] = $list;
		}
		ksort($result, SORT_STRING);

		return $result;
	}

	/**
	 * Parses CREATE TABLE statements into table => column names.
	 * Constraint/index clauses inside the body are skipped.
	 *
	 * @param list<string> $statements
	 * @return array<string, list<string>>
	 */
	public static function parseCreateTableColumns(array $statements): array
	{
		$columns = [];
		foreach ($statements as $statement) {
			if (preg_match('/CREATE\\s+TABLE\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?[`"\\[]?([a-zA-Z0-9_]+)[`"\\]]?\\s*\\((.*)\\)\\s*;?$/s', $statement, $matches) !== 1) {
				continue;
			}
			$table = strtolower($matches[1]);
			foreach (self::splitTopLevel($matches[2]) as $part) {
				$part = ltrim($part);
				if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)/', $part, $col) !== 1) {
					continue;
				}
				$name = strtolower($col[1]);
				if (in_array($name, self::NON_COLUMN_FIRST_WORDS, true)) {
					continue;
				}
				$columns[$table][$name] = true;
			}
		}

		$result = [];
		foreach ($columns as $table => $set) {
			$list = array_keys($set);
			sort($list, SORT_STRING);
			$result[$table] = $list;
		}
		ksort($result, SORT_STRING);

		return $result;
	}

	/**
	 * Splits a CREATE TABLE body on top-level commas (paren- and
	 * quote-aware).
	 *
	 * @return list<string>
	 */
	private static function splitTopLevel(string $body): array
	{
		$parts = [];
		$depth = 0;
		$quote = null;
		$current = '';
		$length = strlen($body);
		for ($i = 0; $i < $length; $i++) {
			$char = $body[$i];
			if ($quote !== null) {
				$current .= $char;
				if ($char === '\\' && $i + 1 < $length) {
					$current .= $body[++$i];
				} elseif ($char === $quote) {
					$quote = null;
				}
				continue;
			}
			if ($char === "'" || $char === '"' || $char === '`') {
				$quote = $char;
			} elseif ($char === '(') {
				$depth++;
			} elseif ($char === ')') {
				$depth--;
			} elseif ($char === ',' && $depth === 0) {
				$parts[] = $current;
				$current = '';
				continue;
			}
			$current .= $char;
		}
		if (trim($current) !== '') {
			$parts[] = $current;
		}

		return $parts;
	}

	private static function classNameOf(string $source): ?string
	{
		if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) !== 1) {
			return null;
		}
		if (preg_match('/^final\s+class\s+(\w+)/m', $source, $cl) !== 1
			&& preg_match('/^class\s+(\w+)/m', $source, $cl) !== 1) {
			return null;
		}

		return trim($ns[1]) . '\\' . $cl[1];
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
