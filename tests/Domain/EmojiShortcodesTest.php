<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Emoji\EmojiShortcodes;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;


final class EmojiShortcodesTest extends TestCase
{
	public function testExtractFindsDistinctTokensInOrder(): void
	{
		self::assertSame(
			['wave', 'party_parrot'],
			EmojiShortcodes::extract('hi :wave: and :party_parrot: then :wave: again'),
		);
	}

	public function testNamespacedTokensKeepTheirHost(): void
	{
		self::assertSame(
			['wave@remote.example'],
			EmojiShortcodes::extract('from afar :wave@remote.example:'),
		);
	}

	public function testTokenBoundariesAvoidFalsePositives(): void
	{
		// Times and doubled colons must not produce emoji tokens.
		self::assertSame([], EmojiShortcodes::extract('meet at 12:30:00 sharp'));
		self::assertSame([], EmojiShortcodes::extract('::wave:: is not a token'));
		self::assertSame([], EmojiShortcodes::extract('a:b:c has no token'));
		self::assertSame(['x'], EmojiShortcodes::extract('(:x:) works in parens'));
	}

	public function testExtractionIsCapped(): void
	{
		$content = '';
		for ($i = 0; $i < 60; $i++) {
			$content .= ':e' . $i . ': ';
		}

		self::assertCount(EmojiShortcodes::MAX_PER_POST, EmojiShortcodes::extract($content));
	}
}
