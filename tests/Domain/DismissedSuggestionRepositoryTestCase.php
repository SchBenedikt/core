<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Discovery\DismissedSuggestion;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both dismissed-suggestion repositories must satisfy.
 *
 * Dismissals are private to their reader: the pair (reader, target) is an
 * upsert and the candidate intersection only ever answers for the reader
 * who asked.
 */
abstract class DismissedSuggestionRepositoryTestCase extends TestCase
{
	abstract protected function repository(): DismissedSuggestionRepository;

	public function testSaveIsAnIdempotentUpsertScopedToTheReader(): void
	{
		$repository = $this->repository();
		$repository->save($this->dismissal('alice', 'carol', '2026-11-11T10:00:00Z'));
		$repository->save($this->dismissal('alice', 'carol', '2026-11-11T11:00:00Z'));
		$repository->save($this->dismissal('bob', 'carol', '2026-11-11T12:00:00Z'));

		self::assertSame(
			['carol'],
			$repository->dismissedAmong('alice', ['carol', 'dave']),
		);
		self::assertSame(
			['carol'],
			$repository->dismissedAmong('bob', ['carol', 'dave']),
		);
		self::assertSame([], $repository->dismissedAmong('mallory', ['carol']));
	}

	public function testDismissedAmongReturnsOnlyTheDismissedCandidates(): void
	{
		$repository = $this->repository();
		$repository->save($this->dismissal('alice', 'carol'));
		$repository->save($this->dismissal('alice', 'erin'));

		self::assertEqualsCanonicalizing(
			['carol', 'erin'],
			$repository->dismissedAmong('alice', ['carol', 'dave', 'erin', 'frank']),
		);
		self::assertSame([], $repository->dismissedAmong('alice', []));
		self::assertSame([], $repository->dismissedAmong('alice', ['frank']));
	}

	public function testTheSameTargetCanBeDismissedByManyReaders(): void
	{
		$repository = $this->repository();
		$repository->save($this->dismissal('alice', 'carol'));
		$repository->save($this->dismissal('bob', 'carol'));

		self::assertSame(['carol'], $repository->dismissedAmong('alice', ['carol']));
		self::assertSame(['carol'], $repository->dismissedAmong('bob', ['carol']));
	}

	private function dismissal(
		string $userId,
		string $targetId,
		string $createdAt = '2026-11-11T10:00:00Z',
	): DismissedSuggestion {
		return new DismissedSuggestion($userId, $targetId, Time::parse($createdAt));
	}
}
