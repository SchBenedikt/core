<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Gif\Gif;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class GifTest extends TestCase
{
	private function gif(string $slug = 'party-parrot', string $title = 'Party parrot'): Gif
	{
		return new Gif(
			$slug,
			$title,
			'att-1',
			'Tenor',
			'CC-BY-4.0',
			Time::parse('2026-11-11T10:00:00Z'),
		);
	}

	public function testSlugMustBeLowercaseCatalogSafe(): void
	{
		$accepted = ['ab', 'a-b_c', 'party-parrot', 'noto-emoji', 'x' . str_repeat('9', 63)];
		foreach ($accepted as $slug) {
			self::assertTrue(Gif::isValidSlug($slug), $slug);
			self::assertSame($slug, $this->gif($slug)->slug);
		}

		$rejected = [
			'',
			'a',
			'has space',
			'Upper',
			'slug!',
			'slug@host.example',
			':wave:',
			str_repeat('a', 65),
		];
		foreach ($rejected as $slug) {
			self::assertFalse(Gif::isValidSlug($slug), $slug);
		}
	}

	public function testSlugIsTrimmedButOtherwiseExact(): void
	{
		self::assertSame('party-parrot', $this->gif('  party-parrot  ')->slug);

		$this->expectException(InvalidArgumentException::class);
		$this->gif('Not A Slug');
	}

	public function testTitleIsRequiredAndBounded(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->gif(title: '   ');
	}

	public function testTitleLengthIsBounded(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->gif(title: str_repeat('t', Gif::MAX_TITLE_LENGTH + 1));
	}

	public function testMetadataFieldsAreOptionalAndBounded(): void
	{
		$gif = new Gif('party-parrot', 'Party parrot', 'att-1', null, null, new DateTimeImmutable());
		self::assertNull($gif->attribution);
		self::assertNull($gif->license);

		$this->expectException(InvalidArgumentException::class);
		new Gif('party-parrot', 'Party parrot', 'att-1', str_repeat('a', Gif::MAX_ATTRIBUTION_LENGTH + 1), null, new DateTimeImmutable());
	}

	public function testAttachmentIdIsRequired(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new Gif('party-parrot', 'Party parrot', '  ', null, null, new DateTimeImmutable());
	}
}
