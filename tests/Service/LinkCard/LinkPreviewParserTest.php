<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\LinkCard;

use AlohaSocial\Core\Service\LinkCard\LinkPreviewParser;
use PHPUnit\Framework\TestCase;

final class LinkPreviewParserTest extends TestCase
{
	public function testOpenGraphMetadataIsExtractedAsText(): void
	{
		$html = '<html><head>'
			. '<meta property="og:title" content="A &amp; B &#8212; C">'
			. '<meta property="og:description" content="First line&#10;second   line">'
			. '<meta property="og:image" content="/cover.png">'
			. '</head><body></body></html>';

		$metadata = LinkPreviewParser::parse($html, 'https://example.com/post');

		self::assertNotNull($metadata);
		self::assertSame('A & B — C', $metadata->title);
		self::assertSame('First line second line', $metadata->description);
		self::assertSame('https://example.com/cover.png', $metadata->imageUrl);
	}

	public function testTwitterAndPlainTitleAreFallbacks(): void
	{
		$html = '<head>'
			. '<meta name="twitter:title" content="Tweet title">'
			. '<meta name="description" content="Plain description">'
			. '<title>Ignored when twitter wins? no - og absent so twitter title</title>'
			. '</head>';

		$metadata = LinkPreviewParser::parse($html, 'https://example.com/');

		self::assertSame('Tweet title', $metadata?->title);
		self::assertSame('Plain description', $metadata?->description);
	}

	public function testDocumentTitleIsTheLastTitleFallback(): void
	{
		$metadata = LinkPreviewParser::parse('<title> Just a title </title>', 'https://example.com/');

		self::assertSame('Just a title', $metadata?->title);
	}

	public function testMalformedAndEmptyDocumentsProduceNoMetadata(): void
	{
		self::assertNull(LinkPreviewParser::parse('', 'https://example.com/'));
		self::assertNull(LinkPreviewParser::parse('<html><body>no head metadata</body></html>', 'https://example.com/'));
		self::assertNull(LinkPreviewParser::parse('<meta property="og:title" content="   ">', 'https://example.com/'));
	}

	public function testMetaWithoutHeadIsStillScanned(): void
	{
		$metadata = LinkPreviewParser::parse(
			'<meta property="og:title" content="Headless"><p>body</p>',
			'https://example.com/',
		);

		self::assertSame('Headless', $metadata?->title);
	}

	public function testRelativeAndUnsafeImageUrlsAreResolvedOrDropped(): void
	{
		$metadata = LinkPreviewParser::parse(
			'<meta property="og:image" content="img/pic.png">',
			'https://example.com/a/b',
		);
		self::assertSame('https://example.com/a/img/pic.png', $metadata?->imageUrl);

		$metadata = LinkPreviewParser::parse(
			'<meta property="og:image" content="javascript:alert(1)">'
			. '<meta property="og:title" content="T">',
			'https://example.com/',
		);
		self::assertNull($metadata?->imageUrl);
		self::assertSame('T', $metadata?->title);
	}
}
