<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Timeline\FeedMarker;
use AlohaSocial\Core\Domain\Timeline\InMemoryFeedMarkerRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class InMemoryFeedMarkerRepositoryTest extends TestCase
{
	public function testMarkersArePrivateMonotonicAndClearable(): void
	{
		$repository = new InMemoryFeedMarkerRepository();

		$repository->save(new FeedMarker(
			id: FeedMarker::idFor('alice', 'home'),
			userId: 'alice',
			feed: 'home',
			anchorPostId: 'post-1',
			anchorAt: Time::parse('2026-11-25T10:00:00Z'),
			updatedAt: Time::parse('2026-11-25T10:00:00Z'),
		));
		$repository->save(new FeedMarker(
			id: FeedMarker::idFor('alice', 'home'),
			userId: 'alice',
			feed: 'home',
			anchorPostId: 'post-0',
			anchorAt: Time::parse('2026-11-25T09:00:00Z'),
			updatedAt: Time::parse('2026-11-25T10:05:00Z'),
		));
		$repository->save(new FeedMarker(
			id: FeedMarker::idFor('alice', 'home'),
			userId: 'alice',
			feed: 'home',
			anchorPostId: 'post-9',
			anchorAt: Time::parse('2026-11-25T10:00:00Z'),
			updatedAt: Time::parse('2026-11-25T10:06:00Z'),
		));

		$saved = $repository->find('alice', 'home');
		self::assertNotNull($saved);
		self::assertSame('post-9', $saved->anchorPostId);
		self::assertNull($repository->find('bob', 'home'));
		self::assertNull($repository->find('alice', 'public'));

		$repository->clear('alice', 'home');
		self::assertNull($repository->find('alice', 'home'));
	}

	public function testCountForUserCountsDistinctFeedsPerAccount(): void
	{
		$repository = new InMemoryFeedMarkerRepository();
		$at = Time::parse('2026-11-25T10:00:00Z');

		self::assertSame(0, $repository->countForUser('alice'));

		foreach (['home', 'public', 'home'] as $feed) {
			$repository->save(new FeedMarker(
				id: FeedMarker::idFor('alice', $feed),
				userId: 'alice',
				feed: $feed,
				anchorPostId: 'post-1',
				anchorAt: $at,
				updatedAt: $at,
			));
		}
		$repository->save(new FeedMarker(
			id: FeedMarker::idFor('bob', 'home'),
			userId: 'bob',
			feed: 'home',
			anchorPostId: 'post-1',
			anchorAt: $at,
			updatedAt: $at,
		));

		self::assertSame(2, $repository->countForUser('alice'));
		self::assertSame(1, $repository->countForUser('bob'));

		$repository->clear('alice', 'public');
		self::assertSame(1, $repository->countForUser('alice'));
	}
}
