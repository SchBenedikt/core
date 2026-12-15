<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Migration\CutoverAccountSource;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_keys;
use function array_unique;
use function count;

/**
 * The contract every {@see CutoverAccountSource} must satisfy,
 * pinned against the same derivations the cutover validator
 * enforces on export: legacy id equals local id (actor URLs
 * derive from it), local ids are unique, actor_url and key_id
 * match the ActivityFactory derivation for the instance, and
 * localUserIds() mirrors the rows in order. Host test suites
 * (standalone, Nextcloud bridge) extend this case with their
 * own fixture.
 */
abstract class CutoverAccountSourceContractTestCase extends TestCase
{
	abstract protected function source(): CutoverAccountSource;

	abstract protected function instanceUrl(): string;

	public function testRowsCarryTheExportIdentityMapping(): void
	{
		$source = $this->source();
		$activities = new ActivityFactory(new ArrayConfig([
			'social' => [ActivityFactory::CONFIG_URL => $this->instanceUrl()],
		]));

		$rows = $source->accountRows();
		self::assertNotEmpty($rows, 'A cutover source for a populated instance must yield rows.');

		$seen = [];
		foreach ($rows as $row) {
			self::assertSame(
				['legacy_user_id', 'local_user_id', 'actor_url', 'key_id'],
				array_keys($row),
				'rows carry exactly the export identity mapping',
			);
			self::assertSame($row['legacy_user_id'], $row['local_user_id'], 'legacy id is the local id (actor URLs derive from it)');
			self::assertSame($activities->actorId($row['local_user_id']), $row['actor_url']);
			self::assertSame($activities->keyId($row['local_user_id']), $row['key_id']);
			self::assertArrayNotHasKey($row['local_user_id'], $seen, 'local user ids are unique');
			$seen[$row['local_user_id']] = true;
		}
	}

	public function testLocalUserIdsMirrorTheRowsInOrder(): void
	{
		$source = $this->source();

		self::assertSame(
			array_column($source->accountRows(), 'local_user_id'),
			$source->localUserIds(),
		);
		self::assertSame(
			count($source->localUserIds()),
			count(array_unique($source->localUserIds())),
			'local user ids are unique',
		);
	}
}
