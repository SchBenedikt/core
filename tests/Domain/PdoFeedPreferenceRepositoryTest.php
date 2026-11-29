<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceSchema;
use AlohaSocial\Core\Domain\Timeline\PdoFeedPreferenceRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoFeedPreferenceRepositoryTest extends TestCase
{
	public function testPreferencesAreOwnerScopedAndReplaceable(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		FeedPreferenceSchema::create($connection);
		$repository = new PdoFeedPreferenceRepository($connection);
		$now = Time::parse('2026-11-25T10:00:00Z');

		self::assertNull($repository->preference('alice'));

		$repository->savePreference(new FeedPreference('alice', true, false, $now));
		$saved = $repository->preference('alice');
		self::assertNotNull($saved);
		self::assertTrue($saved->hideReplies);
		self::assertFalse($saved->hideBoosts);
		self::assertNull($repository->preference('bob'));

		$repository->savePreference(new FeedPreference(
			'alice',
			false,
			true,
			Time::parse('2026-11-25T11:00:00Z'),
		));
		$updated = $repository->preference('alice');
		self::assertNotNull($updated);
		self::assertFalse($updated->hideReplies);
		self::assertTrue($updated->hideBoosts);

		$repository->deletePreference('alice');
		self::assertNull($repository->preference('alice'));
	}
}
