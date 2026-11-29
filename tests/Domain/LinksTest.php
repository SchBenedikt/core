<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Post\Links;
use PHPUnit\Framework\TestCase;

final class LinksTest extends TestCase
{
	public function testExtractFindsHttpLinksOnly(): void
	{
		self::assertSame(
			['https://example.com/a', 'http://example.org/b?x=1'],
			Links::extract('see https://example.com/a, then http://example.org/b?x=1 and ftp://nope plus mailto:a@b.c'),
		);
		self::assertSame([], Links::extract('no links here, and neither is https://'));
	}

	public function testExtractStripsSentencePunctuationAndUnbalancedBrackets(): void
	{
		self::assertSame(
			['https://example.com/a'],
			Links::extract('(see https://example.com/a).'),
		);
		self::assertSame(
			['https://example.com/a_(b)'],
			Links::extract('(see https://example.com/a_(b))'),
		);
		self::assertSame(
			['https://example.com/a'],
			Links::extract('"https://example.com/a!"'),
		);
	}

	public function testExtractNormalizesDeduplicatesAndKeepsFirstOccurrenceOrder(): void
	{
		self::assertSame(
			['https://example.com/a', 'https://example.org/b'],
			Links::extract('HTTPS://EXAMPLE.COM:443/a then https://example.com/a then https://example.org/b'),
		);
		// A fragment is part of the stored identity: exact match, no merging.
		self::assertSame(
			['https://example.com/a', 'https://example.com/a#other'],
			Links::extract('https://example.com/a and https://example.com/a#other'),
		);
	}

	public function testExtractCapsTheNumberOfStoredLinks(): void
	{
		$links = [];
		for ($i = 0; $i < Links::MAX_PER_POST + 5; $i++) {
			$links[] = 'https://example.com/' . $i;
		}

		self::assertCount(Links::MAX_PER_POST, Links::extract(implode(' ', $links)));
	}

	public function testNormalizeCanonicalizesSchemeHostAndDefaultPortOnly(): void
	{
		self::assertSame('https://example.com/a?x=1#f', Links::normalize(' HTTPS://EXAMPLE.COM:443/a?x=1#f '));
		self::assertSame('http://example.com:8080/a', Links::normalize('http://EXAMPLE.com:8080/a'));
		self::assertSame('https://example.com/a?x=1#frag', Links::normalize('https://example.com/a?x=1#frag'));
	}

	public function testNormalizeRejectsNonHttpAndUnboundedValues(): void
	{
		self::assertNull(Links::normalize(''));
		self::assertNull(Links::normalize('not a url'));
		self::assertNull(Links::normalize('ftp://example.com/a'));
		self::assertNull(Links::normalize('https://'));
		self::assertNull(Links::normalize('https://example.com/a b'));
		self::assertNull(Links::normalize('https://example.com/' . str_repeat('a', Links::MAX_URL_LENGTH)));
	}
}
