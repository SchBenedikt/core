<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\RemoteEmojiTag;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class RemoteEmojiTagTest extends TestCase
{
	public function testNameKeepsItsWireForm(): void
	{
		$bare = new RemoteEmojiTag(':wave:', 'remote.example', 'https://remote.example/e.png');
		self::assertSame(':wave:', $bare->name);

		$namespaced = new RemoteEmojiTag(':wave@remote.example:', 'remote.example', 'https://remote.example/e.png');
		self::assertSame(':wave@remote.example:', $namespaced->name);
	}

	public function testNameMustBeAColonWrappedShortcode(): void
	{
		$rejected = 0;
		foreach (['wave', ':wave', 'wave:', '::', ':has space:', ':' . str_repeat('a', 51) . ':'] as $bad) {
			try {
				new RemoteEmojiTag($bad, 'remote.example', 'https://remote.example/e.png');
			} catch (InvalidArgumentException) {
				$rejected++;
			}
		}

		self::assertSame(6, $rejected);
	}

	public function testHostIsNormalizedAndRequired(): void
	{
		$tag = new RemoteEmojiTag(':wave:', '  Remote.Example  ', 'https://remote.example/e.png');
		self::assertSame('remote.example', $tag->host);

		$this->expectException(InvalidArgumentException::class);
		new RemoteEmojiTag(':wave:', '   ', 'https://remote.example/e.png');
	}

	public function testHostSuffixExtractsTheOrigin(): void
	{
		self::assertSame('remote.example', RemoteEmojiTag::hostSuffix(':wave@remote.example:'));
		self::assertNull(RemoteEmojiTag::hostSuffix(':wave:'));
		self::assertNull(RemoteEmojiTag::hostSuffix('not-a-tag'));
	}
}
