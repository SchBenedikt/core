<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Contract;

use AlohaSocial\Core\Contract\TableOwnerMatrix;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_put_contents;
use function glob;
use function is_dir;
use function json_decode;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/**
 * The owner matrix is a gate: every table the core schema creates must
 * be classified against the inventoried Nextcloud tables, and the
 * committed baseline must match the live scan exactly.
 */
final class TableOwnerMatrixTest extends TestCase
{
	public function testCoreTablesScanReadsSchemaConstantsOnly(): void
	{
		$dir = sys_get_temp_dir() . '/table-matrix-' . uniqid();
		mkdir($dir . '/Domain', 0777, true);
		try {
			file_put_contents($dir . '/Domain/PostSchema.php', <<<'PHP'
<?php
final class PostSchema
{
	public const TABLE = 'social_post';
	public const ATTACHMENT_TABLE = 'social_post_attachment';
	public const TABLE_AGAIN = 'social_post';
	public const OTHER = 'not-a-table';
}
PHP);
			file_put_contents($dir . '/Domain/PostService.php', <<<'PHP'
<?php
final class PostService
{
	public const TABLE = 'social_ignored';
}
PHP);

			self::assertSame(
				['social_post', 'social_post_attachment'],
				TableOwnerMatrix::coreTables($dir),
			);
		} finally {
			$this->removeTree($dir);
		}
	}

	public function testExpectedClassifiesSharedAndOnlyTables(): void
	{
		$expected = TableOwnerMatrix::expected(
			['social_core_only', 'social_shared'],
			['social_nextcloud_only', 'social_shared'],
		);

		self::assertSame(['social_shared'], $expected['shared_names']);
		self::assertSame(['social_core_only'], $expected['core_only']);
		self::assertSame(['social_nextcloud_only'], $expected['nextcloud_only']);
		self::assertSame(
			['owner' => 'shared-name', 'nextcloud_table' => 'social_shared'],
			$expected['tables']['social_shared'],
		);
		self::assertSame(
			['owner' => 'core', 'nextcloud_table' => null],
			$expected['tables']['social_core_only'],
		);
	}

	public function testBaselineFixtureMatchesLiveScan(): void
	{
		$path = dirname(__DIR__, 2) . '/' . TableOwnerMatrix::BASELINE_PATH;
		self::assertFileExists($path);

		$baseline = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($baseline);
		self::assertSame(
			$baseline['expected'] ?? null,
			TableOwnerMatrix::expected(
				TableOwnerMatrix::coreTables(dirname(__DIR__, 2) . '/src'),
				$baseline['nextcloud_tables'],
			),
		);
	}

	/**
	 * The ten same-named tables the F2 analysis found: if the Nextcloud
	 * fixture is regenerated and this set moves, the move is a cutover
	 * decision, not a drive-by.
	 */
	public function testSharedNamesAreTheKnownTen(): void
	{
		$path = dirname(__DIR__, 2) . '/' . TableOwnerMatrix::BASELINE_PATH;
		$baseline = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		self::assertSame(
			[
				'social_account_note',
				'social_emoji',
				'social_featured_tag',
				'social_filter',
				'social_gif',
				'social_quote_grant',
				'social_reaction',
				'social_report',
				'social_story',
				'social_story_view',
			],
			$baseline['expected']['shared_names'] ?? null,
		);
	}

	private function removeTree(string $dir): void
	{
		foreach (glob($dir . '/*') ?: [] as $entry) {
			if (is_dir($entry)) {
				$this->removeTree($entry);
			} else {
				unlink($entry);
			}
		}
		rmdir($dir);
	}
}
