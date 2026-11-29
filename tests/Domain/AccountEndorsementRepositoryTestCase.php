<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\AccountEndorsement;
use AlohaSocial\Core\Domain\Account\AccountEndorsementRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both account-endorsement repositories must satisfy.
 *
 * Endorsements are public profile metadata with stable ids. Featuring is
 * idempotent by `(owner, target)` and keeps the original row; the list is
 * newest first.
 */
abstract class AccountEndorsementRepositoryTestCase extends TestCase
{
	abstract protected function repository(): AccountEndorsementRepository;

	private function endorsement(string $id, string $userId, string $targetId, string $at): AccountEndorsement
	{
		return new AccountEndorsement($id, $userId, $targetId, Time::parse($at));
	}

	public function testEndorseIsIdempotentAndScopedToTheOwner(): void
	{
		$repository = $this->repository();

		self::assertTrue($repository->endorse($this->endorsement('e1', 'alice', 'bob', '2026-11-11T10:00:00Z')));
		self::assertFalse($repository->endorse($this->endorsement('e2', 'alice', 'bob', '2026-11-11T11:00:00Z')));

		$found = $repository->find('alice', 'bob');
		self::assertNotNull($found);
		self::assertSame('e1', $found->id);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($found->endorsedAt));

		self::assertNull($repository->find('bob', 'bob'));
		self::assertFalse($repository->isEndorsed('bob', 'bob'));
		self::assertTrue($repository->isEndorsed('alice', 'bob'));

		self::assertTrue($repository->endorse($this->endorsement('e3', 'bob', 'alice', '2026-11-11T10:00:00Z')));
		self::assertTrue($repository->isEndorsed('bob', 'alice'));
	}

	public function testListIsNewestFirstAndPaged(): void
	{
		$repository = $this->repository();
		$repository->endorse($this->endorsement('e1', 'alice', 'bob', '2026-11-11T10:00:00Z'));
		$repository->endorse($this->endorsement('e2', 'alice', 'carol', '2026-11-11T10:02:00Z'));
		$repository->endorse($this->endorsement('e3', 'alice', 'dave', '2026-11-11T10:01:00Z'));
		$repository->endorse($this->endorsement('e4', 'bob', 'alice', '2026-11-11T10:03:00Z'));

		self::assertSame(
			['e2', 'e3', 'e1'],
			array_map(
				static fn (AccountEndorsement $e): string => $e->id,
				$repository->list('alice', 10, 0),
			),
		);
		self::assertSame(
			['e3', 'e1'],
			array_map(
				static fn (AccountEndorsement $e): string => $e->id,
				$repository->list('alice', 2, 1),
			),
		);
		self::assertSame(['e4'], array_map(
			static fn (AccountEndorsement $e): string => $e->id,
			$repository->list('bob', 10, 0),
		));
		self::assertSame([], $repository->list('carol', 10, 0));
	}

	public function testUnendorseIsIdempotentAndOwnerScoped(): void
	{
		$repository = $this->repository();
		$repository->endorse($this->endorsement('e1', 'alice', 'bob', '2026-11-11T10:00:00Z'));

		self::assertFalse($repository->unendorse('bob', 'bob'));
		self::assertTrue($repository->isEndorsed('alice', 'bob'));

		self::assertTrue($repository->unendorse('alice', 'bob'));
		self::assertFalse($repository->isEndorsed('alice', 'bob'));
		self::assertNull($repository->find('alice', 'bob'));
		self::assertFalse($repository->unendorse('alice', 'bob'));
	}
}
