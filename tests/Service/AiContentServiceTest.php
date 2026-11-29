<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\AiContentService;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_values;

/**
 * The AI-content label is declared metadata: a hashtag in the labelling set.
 * These tests pin the matching rules — case-insensitive, `#`-stripped,
 * administrator tags additive, and the deliberately ambiguous `#ai` never
 * counting no matter where it comes from.
 */
final class AiContentServiceTest extends TestCase
{
	private function service(string $configured = ''): AiContentService
	{
		return new AiContentService(new ArrayConfig([
			AiContentService::CONFIG_APP => [AiContentService::CONFIG_TAGS => $configured],
		]));
	}

	public function testDefaultLabelsMatchCaseInsensitivelyWithoutTheHash(): void
	{
		$service = $this->service();

		self::assertSame('aiart', $service->aiTag('a piece #AIArt I made'));
		self::assertTrue($service->isAiGenerated('made with #Midjourney'));
		self::assertTrue($service->isAiGenerated('rendered in #SDXL'));
	}

	public function testTheBareAiTagNeverCounts(): void
	{
		$service = $this->service();

		self::assertNull($service->aiTag('tagged #ai only'));
		self::assertFalse($service->isAiGenerated('#Ai and #aI'));
		self::assertFalse($service->isAiGenerated('plain text, no tags'));
	}

	public function testTheFirstMatchingTagIsReported(): void
	{
		$service = $this->service();

		self::assertSame('aiart', $service->aiTag('#aiart and later #midjourney'));
	}

	public function testHashtagBoundariesAreRespected(): void
	{
		$service = $this->service();

		// `#` inside a word or run onto letters is not a tag boundary the
		// extractor accepts, so it cannot label anything.
		self::assertFalse($service->isAiGenerated('email me at aiart#x'));
		self::assertTrue($service->isAiGenerated('a #aiart! with punctuation'));
	}

	public function testConfiguredTagsAreAddedToTheDefaults(): void
	{
		$service = $this->service('mytag, #Second_Tag');

		self::assertSame('mytag', $service->aiTag('a #MYTAG piece'));
		self::assertSame('second_tag', $service->aiTag('a #second_tag piece'));
		// The defaults still apply.
		self::assertTrue($service->isAiGenerated('a #aiart piece'));
	}

	public function testAJsonListIsAcceptedLikeTheCommaSpelling(): void
	{
		$service = $this->service('["jsonlabel", "#hashlabel"]');

		self::assertSame('jsonlabel', $service->aiTag('#JsonLabel'));
		self::assertSame('hashlabel', $service->aiTag('#hashlabel'));
	}

	public function testTheAiTagIsRemovedEvenWhenAnAdministratorAddsIt(): void
	{
		$service = $this->service('ai, aiart');

		self::assertFalse($service->isAiGenerated('#ai'));
		self::assertSame('aiart', $service->aiTag('#aiart'));
	}

	public function testEmptyAndMalformedConfigurationAddsNothing(): void
	{
		foreach (['', '   ', '["unclosed'] as $configured) {
			$service = $this->service($configured);

			// The defaults still apply; the malformed value adds no tag.
			self::assertTrue($service->isAiGenerated('#aiart'), $configured);
			self::assertFalse($service->isAiGenerated('#unclosed'), $configured);
		}
	}

	public function testTagsAreNormalizedAndDeduplicated(): void
	{
		$service = $this->service('AIART, #aiart, AiArt');

		$tags = $service->tags();
		$aiArt = array_values(array_filter($tags, static fn (string $tag): bool => $tag === 'aiart'));

		self::assertCount(1, $aiArt);
		self::assertNotContains('ai', $tags);
	}
}
