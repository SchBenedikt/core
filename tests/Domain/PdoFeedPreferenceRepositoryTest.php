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

	public function testReplyModeRoundTrips(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		FeedPreferenceSchema::create($connection);
		$repository = new PdoFeedPreferenceRepository($connection);
		$now = Time::parse('2026-11-25T10:00:00Z');

		// `followed` keeps the legacy flag clear: replies are not all hidden.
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

		$repository->savePreference(new FeedPreference(
			'alice',
			false,
			false,
			$now,
			replyMode: FeedPreference::REPLY_MODE_ALL,
		));
		$updated = $repository->preference('alice');
		self::assertNotNull($updated);
		self::assertSame(FeedPreference::REPLY_MODE_ALL, $updated->replyMode);
	}

	public function testARowWrittenBeforeReplyModesKeepsTheLegacyReading(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		FeedPreferenceSchema::create($connection);
		$repository = new PdoFeedPreferenceRepository($connection);

		// A row the upgrade left NULL reads its mode off hide_replies, so a
		// reader who hid replies still hides them.
		$connection->execute(
			'INSERT INTO ' . FeedPreferenceSchema::TABLE
			. ' (user_id, hide_replies, hide_boosts, thread_sort, reply_mode, updated_at)'
			. ' VALUES (:user_id, 1, 0, :thread_sort, NULL, :updated_at)',
			[
				'user_id' => 'alice',
				'thread_sort' => FeedPreference::DEFAULT_THREAD_SORT,
				'updated_at' => '2026-11-25T10:00:00Z',
			],
		);
		$legacy = $repository->preference('alice');
		self::assertNotNull($legacy);
		self::assertSame(FeedPreference::REPLY_MODE_NONE, $legacy->replyMode);
		self::assertTrue($legacy->hideReplies);

		// An unrecognized stored value is treated like a missing one rather
		// than trusted.
		$connection->execute(
			'UPDATE ' . FeedPreferenceSchema::TABLE . ' SET reply_mode = :reply_mode WHERE user_id = :user_id',
			['reply_mode' => 'sideways', 'user_id' => 'alice'],
		);
		$recovered = $repository->preference('alice');
		self::assertNotNull($recovered);
		self::assertSame(FeedPreference::REPLY_MODE_NONE, $recovered->replyMode);
		self::assertTrue($recovered->hideReplies);
	}

	public function testSourcesAndLanguagesRoundTrip(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		FeedPreferenceSchema::create($connection);
		$repository = new PdoFeedPreferenceRepository($connection);
		$now = Time::parse('2026-11-25T10:00:00Z');

		$repository->savePreference(new FeedPreference(
			'alice',
			true,
			false,
			$now,
			sources: ['remote'],
			languages: ['en', 'pt-BR'],
		));
		$saved = $repository->preference('alice');
		self::assertNotNull($saved);
		self::assertSame(['remote'], $saved->sources);
		self::assertSame(['en', 'pt-br'], $saved->languages);

		// A row written before the columns existed reads the show-everything
		// defaults the schema default encodes.
		$connection->execute(
			'INSERT INTO ' . FeedPreferenceSchema::TABLE
			. ' (user_id, hide_replies, hide_boosts, updated_at)'
			. ' VALUES (:user_id, 1, 0, :updated_at)',
			['user_id' => 'bob', 'updated_at' => '2026-11-25T10:00:00Z'],
		);
		$legacy = $repository->preference('bob');
		self::assertNotNull($legacy);
		self::assertSame(FeedPreference::SOURCES, $legacy->sources);
		self::assertSame([], $legacy->languages);
	}
}
