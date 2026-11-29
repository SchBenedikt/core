<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Preference\InMemoryUserPreferenceRepository;
use AlohaSocial\Core\Domain\Preference\PdoUserPreferenceRepository;
use AlohaSocial\Core\Domain\Preference\UserPreference;
use AlohaSocial\Core\Domain\Preference\UserPreferenceSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

final class UserPreferenceRepositoryTest extends TestCase
{
	public function testInMemoryPreferencesAreOwnerScopedAndReplaceable(): void
	{
		$repository = new InMemoryUserPreferenceRepository();
		$now = Time::parse('2026-11-25T10:00:00Z');

		self::assertNull($repository->preference('alice'));

		$repository->savePreference(new UserPreference(
			'alice',
			Visibility::Followers,
			'de',
			true,
			'hide_all',
			true,
			false,
			$now,
		));

		$saved = $repository->preference('alice');
		self::assertNotNull($saved);
		self::assertSame(Visibility::Followers, $saved->postingVisibility);
		self::assertSame('hide_all', $saved->mediaChoice);
		self::assertTrue($saved->hideAi);
		self::assertFalse($saved->hideCounts);
		self::assertNull($repository->preference('bob'));

		$repository->deletePreference('alice');
		self::assertNull($repository->preference('alice'));
	}

	public function testPdoPreferencesRoundTripAndReplace(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		UserPreferenceSchema::create($connection);
		$repository = new PdoUserPreferenceRepository($connection);
		$now = Time::parse('2026-11-25T10:00:00Z');

		self::assertNull($repository->preference('alice'));

		$repository->savePreference(new UserPreference(
			'alice',
			Visibility::Unlisted,
			'en',
			false,
			'show_all',
			false,
			true,
			$now,
		));

		$saved = $repository->preference('alice');
		self::assertNotNull($saved);
		self::assertSame(Visibility::Unlisted, $saved->postingVisibility);
		self::assertSame('en', $saved->postingLanguage);
		self::assertFalse($saved->postingSensitive);
		self::assertSame('show_all', $saved->mediaChoice);
		self::assertFalse($saved->hideAi);
		self::assertTrue($saved->hideCounts);
		self::assertNull($repository->preference('bob'));

		$repository->savePreference($saved->with(
			Visibility::Direct,
			null,
			true,
			'default',
			true,
			false,
			Time::parse('2026-11-25T11:00:00Z'),
		));

		$updated = $repository->preference('alice');
		self::assertNotNull($updated);
		self::assertSame(Visibility::Direct, $updated->postingVisibility);
		self::assertNull($updated->postingLanguage);
		self::assertTrue($updated->postingSensitive);
		self::assertSame('default', $updated->mediaChoice);
		self::assertTrue($updated->hideAi);
		self::assertFalse($updated->hideCounts);

		$repository->deletePreference('alice');
		self::assertNull($repository->preference('alice'));
	}
}
