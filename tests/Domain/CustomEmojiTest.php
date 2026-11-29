<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class CustomEmojiTest extends TestCase
{
	public function testShortcodeMustBeABarePickerName(): void
	{
		$rejected = 0;
		foreach (['', 'has space', ':wave:', 'wave@remote.example', 'wave!', str_repeat('a', 51)] as $bad) {
			try {
				new CustomEmoji($bad, null, true, 'att-1');
			} catch (InvalidArgumentException) {
				$rejected++;
			}
		}

		self::assertSame(6, $rejected);
	}

	public function testCategoryIsOptionalAndBounded(): void
	{
		$emoji = new CustomEmoji('wave', '  gestures  ', true, 'att-1');
		self::assertSame('gestures', $emoji->category);

		$none = new CustomEmoji('wave', '   ', true, 'att-1');
		self::assertNull($none->category);

		$this->expectException(InvalidArgumentException::class);
		new CustomEmoji('wave', str_repeat('c', 65), true, 'att-1');
	}

	public function testAttachmentIdIsRequired(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new CustomEmoji('wave', null, true, '  ');
	}

	public function testContentTokenMatchingRejectsNamespacedShortcodes(): void
	{
		self::assertTrue(CustomEmoji::matchesContentToken('wave'));
		self::assertTrue(CustomEmoji::matchesContentToken(str_repeat('a', 50)));
		self::assertFalse(CustomEmoji::matchesContentToken('wave@remote.example'));
		self::assertFalse(CustomEmoji::matchesContentToken(':wave:'));
		self::assertFalse(CustomEmoji::matchesContentToken(''));
	}
}

