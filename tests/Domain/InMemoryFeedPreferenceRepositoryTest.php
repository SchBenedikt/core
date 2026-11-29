<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\InMemoryFeedPreferenceRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class InMemoryFeedPreferenceRepositoryTest extends TestCase
{
	public function testPreferencesAreOwnerScopedAndReplaceable(): void
	{
		$repository = new InMemoryFeedPreferenceRepository();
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

	public function testReplyModeRoundTrips(): void
	{
		$repository = new InMemoryFeedPreferenceRepository();
		$now = Time::parse('2026-11-25T10:00:00Z');

		$repository->savePreference(new FeedPreference(
			'alice',
			false,
			false,
			$now,
			replyMode: FeedPreference::REPLY_MODE_FOLLOWED,
		));
		$saved = $repository->preference('alice');
		self::assertNotNull($saved);
		self::assertSame(FeedPreference::REPLY_MODE_FOLLOWED, $saved->replyMode);
		self::assertFalse($saved->hideReplies);
	}

	public function testSourcesAndLanguagesRoundTrip(): void
	{
		$repository = new InMemoryFeedPreferenceRepository();
		$now = Time::parse('2026-11-25T10:00:00Z');

		$repository->savePreference(new FeedPreference(
			'alice',
			true,
			false,
			$now,
			sources: ['local'],
			languages: ['de'],
		));
		$saved = $repository->preference('alice');
		self::assertNotNull($saved);
		self::assertSame(['local'], $saved->sources);
		self::assertSame(['de'], $saved->languages);
	}
}
