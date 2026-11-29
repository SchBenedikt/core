<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\FeaturedTag;
use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both featured-tag repositories must satisfy.
 *
 * Featured tags are public profile metadata but writes stay owner-scoped.
 * Featuring is idempotent and keeps the original timestamp; the profile
 * order is oldest first with the tag ascending on a tie.
 */
abstract class FeaturedTagRepositoryTestCase extends TestCase
{
	abstract protected function repository(): FeaturedTagRepository;

	public function testFeatureIsIdempotentAndScopedToTheAccount(): void
	{
		$repository = $this->repository();

		self::assertTrue($repository->feature('alice', 'devops', Time::parse('2026-11-11T10:00:00Z')));
		self::assertFalse($repository->feature('alice', 'devops', Time::parse('2026-11-11T11:00:00Z')));
		self::assertSame(
			'2026-11-11T10:00:00Z',
			Time::format($repository->find('alice', 'devops')?->featuredAt ?? Time::parse('2026-11-11T00:00:00Z')),
		);
		self::assertNull($repository->find('bob', 'devops'));
		self::assertSame(1, $repository->count('alice'));
		self::assertSame(0, $repository->count('bob'));

		self::assertTrue($repository->feature('bob', 'devops', Time::parse('2026-11-11T10:00:00Z')));
		self::assertSame(1, $repository->count('bob'));
	}

	public function testListIsProfileOrderOldestFirst(): void
	{
		$repository = $this->repository();
		$repository->feature('alice', 'bbb', Time::parse('2026-11-11T10:00:00Z'));
		$repository->feature('alice', 'aaa', Time::parse('2026-11-11T10:00:00Z'));
		$repository->feature('alice', 'ccc', Time::parse('2026-11-11T10:02:00Z'));
		$repository->feature('bob', 'other', Time::parse('2026-11-11T10:01:00Z'));

		self::assertSame(
			['aaa', 'bbb', 'ccc'],
			array_map(static fn (FeaturedTag $tag): string => $tag->tag, $repository->list('alice')),
		);
		self::assertSame(['other'], $repository->tags('bob'));
		self::assertSame([], $repository->list('carol'));
	}

	public function testUnfeatureIsIdempotentAndOwnerScoped(): void
	{
		$repository = $this->repository();
		$repository->feature('alice', 'devops', Time::parse('2026-11-11T10:00:00Z'));

		self::assertFalse($repository->unfeature('bob', 'devops'));
		self::assertNotNull($repository->find('alice', 'devops'));

		self::assertTrue($repository->unfeature('alice', 'devops'));
		self::assertNull($repository->find('alice', 'devops'));
		self::assertFalse($repository->unfeature('alice', 'devops'));
		self::assertSame(0, $repository->count('alice'));
	}
}
