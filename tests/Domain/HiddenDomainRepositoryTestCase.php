<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both hidden-domain repositories must satisfy.
 *
 * Hides are private, so every read and delete is scoped to the owner. The
 * pair is an upsert, the list is newest-first with the domain as the
 * tie-break, and the flat domain list feeds the timeline eligibility check.
 */
abstract class HiddenDomainRepositoryTestCase extends TestCase
{
	abstract protected function repository(): HiddenDomainRepository;

	public function testSaveFindAndRemoveAreScopedToTheOwner(): void
	{
		$repository = $this->repository();
		$repository->save($this->hidden('alice', 'bad.example'));

		self::assertSame('bad.example', $repository->find('alice', 'bad.example')?->domain);
		self::assertNull($repository->find('carol', 'bad.example'));
		self::assertNull($repository->find('alice', 'other.example'));

		self::assertFalse($repository->remove('carol', 'bad.example'));
		self::assertNotNull($repository->find('alice', 'bad.example'));

		self::assertTrue($repository->remove('alice', 'bad.example'));
		self::assertNull($repository->find('alice', 'bad.example'));
		self::assertFalse($repository->remove('alice', 'bad.example'));
	}

	public function testSavingTheSamePairUpdatesTheTimestamp(): void
	{
		$repository = $this->repository();
		$repository->save($this->hidden('alice', 'bad.example', '2026-11-11T10:00:00Z'));
		$repository->save($this->hidden('alice', 'bad.example', '2026-11-11T11:00:00Z'));

		$hidden = $repository->find('alice', 'bad.example');

		self::assertNotNull($hidden);
		self::assertSame('2026-11-11T11:00:00Z', $hidden->createdAt->format('Y-m-d\TH:i:s\Z'));
		self::assertCount(1, $repository->forUser('alice', 10));
	}

	public function testHidesAreNewestFirstWithDomainAsTieBreak(): void
	{
		$repository = $this->repository();
		$repository->save($this->hidden('alice', 'a.example', '2026-11-11T10:00:00Z'));
		$repository->save($this->hidden('alice', 'c.example', '2026-11-11T10:02:00Z'));
		$repository->save($this->hidden('alice', 'b.example', '2026-11-11T10:02:00Z'));
		$repository->save($this->hidden('carol', 'd.example', '2026-11-11T10:03:00Z'));

		self::assertSame(
			['c.example', 'b.example', 'a.example'],
			array_map(
				static fn (HiddenDomain $hidden): string => $hidden->domain,
				$repository->forUser('alice', 10),
			),
		);
	}

	public function testTheCursorPagesBackwardsWithoutRepeating(): void
	{
		$repository = $this->repository();
		$repository->save($this->hidden('alice', 'a.example', '2026-11-11T10:00:00Z'));
		$repository->save($this->hidden('alice', 'b.example', '2026-11-11T10:01:00Z'));
		$repository->save($this->hidden('alice', 'c.example', '2026-11-11T10:02:00Z'));

		$first = $repository->forUser('alice', 2);
		self::assertSame(['c.example', 'b.example'], array_map(
			static fn (HiddenDomain $hidden): string => $hidden->domain,
			$first,
		));

		$last = $first[array_key_last($first)];
		$second = $repository->forUser(
			'alice',
			2,
			$last->createdAt,
			$last->domain,
		);

		self::assertSame(['a.example'], array_map(
			static fn (HiddenDomain $hidden): string => $hidden->domain,
			$second,
		));
	}

	public function testDomainsForListsOnlyTheOwnersDomains(): void
	{
		$repository = $this->repository();
		$repository->save($this->hidden('alice', 'a.example'));
		$repository->save($this->hidden('alice', 'b.example'));
		$repository->save($this->hidden('carol', 'c.example'));

		self::assertEqualsCanonicalizing(
			['a.example', 'b.example'],
			$repository->domainsFor('alice'),
		);
		self::assertSame(['c.example'], $repository->domainsFor('carol'));
		self::assertSame([], $repository->domainsFor('mallory'));
	}

	public function testUserIdsForDomainListsEveryAccountHidingIt(): void
	{
		$repository = $this->repository();
		$repository->save($this->hidden('alice', 'bad.example'));
		$repository->save($this->hidden('bob', 'bad.example'));
		$repository->save($this->hidden('carol', 'other.example'));

		self::assertSame(['alice', 'bob'], $repository->userIdsForDomain('bad.example'));
		self::assertSame([], $repository->userIdsForDomain('missing.example'));
	}

	private function hidden(string $userId, string $domain, string $createdAt = '2026-11-11T10:00:00Z'): HiddenDomain
	{
		return new HiddenDomain($userId, $domain, Time::parse($createdAt));
	}
}
