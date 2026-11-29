<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoFeedGenerator;
use PHPUnit\Framework\TestCase;

final class AtprotoFeedGeneratorTest extends TestCase
{
	public function testAGeneratorViewIsReadWithItsIdentity(): void
	{
		$generator = AtprotoFeedGenerator::fromView([
			'uri' => 'at://did:plc:alice/app.bsky.feed.generator/hot',
			'cid' => 'bafy-gen',
			'did' => 'did:plc:alice',
			'creator' => ['did' => 'did:plc:alice', 'handle' => 'alice.test'],
			'displayName' => 'Hot',
			'likeCount' => 3,
		]);

		self::assertNotNull($generator);
		self::assertSame('at://did:plc:alice/app.bsky.feed.generator/hot', $generator->uri);
		self::assertSame('bafy-gen', $generator->cid);
		self::assertSame('alice.test', $generator->creatorHandle);
	}

	public function testAnUnusableViewIsSkippedRatherThanGuessed(): void
	{
		self::assertNull(AtprotoFeedGenerator::fromView(['cid' => 'bafy']));
		self::assertNull(AtprotoFeedGenerator::fromView([
			'uri' => 'at://did:plc:alice/app.bsky.graph.list/abc',
			'cid' => 'bafy',
			'did' => 'did:plc:alice',
		]));
	}

	public function testOnlyGeneratorUrisAreAccepted(): void
	{
		self::assertTrue(AtprotoFeedGenerator::isGeneratorUri('at://did:plc:alice/app.bsky.feed.generator/hot'));
		self::assertFalse(AtprotoFeedGenerator::isGeneratorUri('at://did:plc:alice/app.bsky.feed.post/hot'));
		self::assertFalse(AtprotoFeedGenerator::isGeneratorUri('https://bsky.app/profile/alice.test/feed/hot'));
		self::assertFalse(AtprotoFeedGenerator::isGeneratorUri(''));
	}
}
