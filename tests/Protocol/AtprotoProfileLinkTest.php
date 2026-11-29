<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Protocol\Atproto\AtprotoProfileLink;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AtprotoProfileLinkTest extends TestCase
{
	public function testALinkKeepsItsUrlTitleAndIcon(): void
	{
		$link = new AtprotoProfileLink(
			'https://example.com/docs',
			'  Read the docs  ',
		);

		self::assertSame('https://example.com/docs', $link->url);
		self::assertSame('Read the docs', $link->title);
		self::assertNull($link->icon);
	}

	public function testTheUrlIsTrimmed(): void
	{
		$link = new AtprotoProfileLink('  https://example.com  ');

		self::assertSame('https://example.com', $link->url);
	}

	public function testAPlainHttpUrlIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoProfileLink('http://example.com');
	}

	public function testAUrlWithoutAHostIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoProfileLink('https://');
	}

	public function testAnEmptyUrlIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoProfileLink('   ');
	}

	public function testAnOverlongUrlIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoProfileLink('https://example.com/' . str_repeat('a', 2048));
	}

	public function testATitleLongerThanTheLexiconAllowsIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoProfileLink('https://example.com', str_repeat('a', 41));
	}

	public function testAnEmptyTitleIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoProfileLink('https://example.com', '   ');
	}
}
