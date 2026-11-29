<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\LinkCard\LinkExtractor;
use PHPUnit\Framework\TestCase;

final class LinkExtractorTest extends TestCase
{
	public function testFirstReturnsTheFirstEligibleLinkNormalized(): void
	{
		self::assertSame(
			'https://example.com/path?q=1',
			LinkExtractor::first('see https://EXAMPLE.com:443/path?q=1#frag and https://other.example/x'),
		);
	}

	public function testFirstSkipsIneligibleCandidates(): void
	{
		self::assertSame(
			'https://ok.example/',
			LinkExtractor::first('ftp://no.example https://user:pw@bad.example https://ok.example'),
		);
	}

	public function testFirstReturnsNullWithoutLinks(): void
	{
		self::assertNull(LinkExtractor::first('no links here'));
		self::assertNull(LinkExtractor::first('mailto:a@b.example only'));
	}

	public function testTrailingPunctuationIsNotPartOfTheUrl(): void
	{
		self::assertSame(
			'https://example.com/post',
			LinkExtractor::first('Read https://example.com/post.'),
		);
	}

	public function testNormalizeCanonicalizesSchemeHostPortAndFragment(): void
	{
		self::assertSame(
			'https://example.com/a?x=1',
			LinkExtractor::normalize('HTTPS://Example.COM:443/a?x=1#section'),
		);
		self::assertSame(
			'http://example.com:8080/a',
			LinkExtractor::normalize('http://example.com:8080/a'),
		);
	}

	public function testNormalizeRejectsUnsafeUrls(): void
	{
		self::assertNull(LinkExtractor::normalize('javascript:alert(1)'));
		self::assertNull(LinkExtractor::normalize('https://user@example.com/'));
		self::assertNull(LinkExtractor::normalize('not a url'));
		self::assertNull(LinkExtractor::normalize(''));
	}

	public function testResolveHandlesRelativeReferences(): void
	{
		$base = 'https://example.com/blog/post';

		self::assertSame('https://example.com/img.png', LinkExtractor::resolve($base, '/img.png'));
		self::assertSame('https://example.com/blog/img.png', LinkExtractor::resolve($base, 'img.png'));
		self::assertSame('https://cdn.example.com/x.png', LinkExtractor::resolve($base, '//cdn.example.com/x.png'));
		self::assertSame('https://other.example/y.png', LinkExtractor::resolve($base, 'https://other.example/y.png'));
		self::assertNull(LinkExtractor::resolve($base, 'javascript:alert(1)'));
		self::assertNull(LinkExtractor::resolve($base, ''));
	}
}
