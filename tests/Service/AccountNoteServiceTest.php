<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Account\AccountNote;
use AlohaSocial\Core\Domain\Account\InMemoryAccountNoteRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\AccountNoteService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * Private owner-scoped account notes.
 */
final class AccountNoteServiceTest extends TestCase
{
	private InMemoryAccountNoteRepository $notes;

	private AccountNoteService $service;

	protected function setUp(): void
	{
		$this->notes = new InMemoryAccountNoteRepository();
		$this->service = new AccountNoteService(
			$this->notes,
			new FrozenClock(Time::parse('2026-11-25T12:00:00Z')),
		);
	}

	public function testSetStoresAndGetReadsTheOwnersNoteOnly(): void
	{
		self::assertTrue($this->service->set('alice', 'bob', 'met at the fair'));

		$note = $this->service->note('alice', 'bob');
		self::assertInstanceOf(AccountNote::class, $note);
		self::assertSame('met at the fair', $note->comment);
		self::assertSame('2026-11-25T12:00:00Z', Time::format($note->createdAt));

		self::assertNull($this->service->note('bob', 'bob'));
		self::assertNull($this->service->note('alice', 'carol'));
	}

	public function testBlankCommentClearsTheNote(): void
	{
		$this->service->set('alice', 'bob', 'first');

		self::assertFalse($this->service->set('alice', 'bob', '   '));
		self::assertNull($this->service->note('alice', 'bob'));
		self::assertFalse($this->service->set('alice', 'bob', ''));
	}

	public function testSetRejectsNonStringAndOverlongComments(): void
	{
		$this->expectException(ValidationException::class);
		$this->service->set('alice', 'bob', ['not', 'a', 'string']);
	}

	public function testSetRejectsCommentsOverTheCharacterLimit(): void
	{
		$this->expectException(ValidationException::class);
		$this->service->set('alice', 'bob', str_repeat('x', AccountNote::MAX_COMMENT_LENGTH + 1));
	}

	public function testSetAcceptsExactlyTheCharacterLimit(): void
	{
		$comment = str_repeat('x', AccountNote::MAX_COMMENT_LENGTH);
		self::assertTrue($this->service->set('alice', 'bob', $comment));
		self::assertSame($comment, $this->service->note('alice', 'bob')?->comment);
	}
}
