<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Account\AccountNote;
use AlohaSocial\Core\Domain\Account\AccountNoteRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both account-note repositories must satisfy.
 *
 * Notes are private owner-scoped metadata: every read and write leads with
 * the owner id. Saving an existing `(owner, target)` pair replaces the
 * comment and refreshes `updated_at` while keeping `created_at`.
 */
abstract class AccountNoteRepositoryTestCase extends TestCase
{
	abstract protected function repository(): AccountNoteRepository;

	public function testSaveFindAndRemoveAreOwnerScoped(): void
	{
		$repository = $this->repository();
		$now = Time::parse('2026-11-11T10:00:00Z');

		$repository->save(new AccountNote('alice', 'bob', 'met at the fair', $now, $now));

		$note = $repository->find('alice', 'bob');
		self::assertNotNull($note);
		self::assertSame('met at the fair', $note->comment);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($note->createdAt));
		self::assertSame('2026-11-11T10:00:00Z', Time::format($note->updatedAt));

		self::assertNull($repository->find('bob', 'bob'));
		self::assertNull($repository->find('alice', 'carol'));
		self::assertFalse($repository->remove('bob', 'bob'));
		self::assertNotNull($repository->find('alice', 'bob'));

		self::assertTrue($repository->remove('alice', 'bob'));
		self::assertNull($repository->find('alice', 'bob'));
		self::assertFalse($repository->remove('alice', 'bob'));
	}

	public function testSaveReplacesCommentAndKeepsCreatedAt(): void
	{
		$repository = $this->repository();
		$created = Time::parse('2026-11-11T10:00:00Z');
		$updated = Time::parse('2026-11-11T12:00:00Z');

		$repository->save(new AccountNote('alice', 'bob', 'first', $created, $created));
		$repository->save(new AccountNote('alice', 'bob', 'second', $updated, $updated));

		$note = $repository->find('alice', 'bob');
		self::assertNotNull($note);
		self::assertSame('second', $note->comment);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($note->createdAt));
		self::assertSame('2026-11-11T12:00:00Z', Time::format($note->updatedAt));
	}

	public function testNotesAboutRemoteActorUrlsRoundTrip(): void
	{
		$repository = $this->repository();
		$now = Time::parse('2026-11-11T10:00:00Z');
		$target = 'https://remote.example/@carol';

		$repository->save(new AccountNote('alice', $target, 'remote note', $now, $now));

		$note = $repository->find('alice', $target);
		self::assertNotNull($note);
		self::assertSame($target, $note->targetId);
		self::assertSame('remote note', $note->comment);
	}
}
