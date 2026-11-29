<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Post\ReplyRule;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use function implode;
use function str_repeat;

/**
 * The reply rule is the one string the API, the storage and the wire share,
 * so its normalization is pinned part by part: what survives, in which order,
 * and what an unreadable rule becomes.
 */
final class ReplyRuleTest extends TestCase
{
	public function testAnAbsentOrEmptyRuleMeansEveryone(): void
	{
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::forAuthor(null));
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::forAuthor(''));
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::forAuthor('  '));
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::forAuthor('everyone'));
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::forAuthor('Everyone'));
	}

	public function testNobodyStandsAlone(): void
	{
		self::assertSame(ReplyRule::NOBODY, ReplyRule::forAuthor('nobody'));
		self::assertSame(ReplyRule::NOBODY, ReplyRule::forAuthor('NOBODY'));
		// "nobody" combined with other parts is not the bare keyword: the
		// known parts still apply.
		self::assertSame('followers', ReplyRule::forAuthor('nobody,followers'));
	}

	public function testPlainPartsKeepTheirCanonicalOrder(): void
	{
		self::assertSame('followers,mentioned', ReplyRule::normalize('mentioned,followers'));
		self::assertSame('followers,following,mentioned', ReplyRule::normalize('mentioned,following,followers'));
		self::assertSame('followers,following', ReplyRule::normalize('following,followers'));
	}

	public function testDuplicatesAndWhitespaceAreRemoved(): void
	{
		self::assertSame('followers', ReplyRule::normalize(' followers , followers '));
		self::assertSame('followers,mentioned', ReplyRule::normalize('mentioned,,followers'));
	}

	public function testListPartsAreKeptAfterThePlainParts(): void
	{
		// List parts keep the author's order after the plain parts.
		self::assertSame('list:7,list:3', ReplyRule::normalize('list:7,list:3'));
		self::assertSame('followers,list:3', ReplyRule::normalize('list:3,followers'));
	}

	public function testMalformedListPartsAreNotLists(): void
	{
		self::assertFalse(ReplyRule::isListPart('list:'));
		self::assertFalse(ReplyRule::isListPart('list:has space'));
		self::assertFalse(ReplyRule::isListPart('followers'));
		// The id alphabet is the repository's; syntactically any bounded
		// token after the prefix is a list reference.
		self::assertTrue(ReplyRule::isListPart('list:abc'));
		self::assertTrue(ReplyRule::isListPart('list:list-id-1'));
	}

	public function testAnUnreadableRuleFailsClosedForTheAuthor(): void
	{
		// normalize() alone reads garbage as everyone; forAuthor() knows the
		// author asked for a restriction, so it stores nobody instead.
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::normalize('bogus'));
		self::assertSame(ReplyRule::NOBODY, ReplyRule::forAuthor('bogus'));
		self::assertSame(ReplyRule::NOBODY, ReplyRule::forAuthor('list:'));
	}

	public function testAtMostFivePartsSurvive(): void
	{
		$rule = ReplyRule::normalize('followers,following,mentioned,list:1,list:2,list:3,list:4,list:5,list:6');

		self::assertSame(['followers', 'following', 'mentioned', 'list:1', 'list:2'], explode(',', $rule));
	}

	public function testFromStoredIsTolerant(): void
	{
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::fromStored(null)->rule);
		self::assertSame(ReplyRule::EVERYONE, ReplyRule::fromStored('garbage')->rule);
		self::assertSame('followers', ReplyRule::fromStored(' followers ')->rule);
	}

	public function testIsRestricted(): void
	{
		self::assertFalse(ReplyRule::fromStored('everyone')->isRestricted());
		self::assertTrue(ReplyRule::fromStored('nobody')->isRestricted());
		self::assertTrue(ReplyRule::fromStored('followers')->isRestricted());
	}

	public function testListIds(): void
	{
		$rule = ReplyRule::fromStored('followers,list:3,list:7');

		self::assertTrue($rule->hasListParts());
		self::assertSame(['3', '7'], $rule->listIds());
		self::assertSame(['followers', 'list:3', 'list:7'], $rule->parts());
	}

	public function testDescribeNamesWhoMayReply(): void
	{
		self::assertSame('The author of this post allows no replies.', ReplyRule::fromStored('nobody')->describe());
		self::assertSame(
			"The author of this post allows replies only from the author's followers.",
			ReplyRule::fromStored('followers')->describe(),
		);
		self::assertSame(
			'The author of this post allows replies only from the accounts the post mentions.',
			ReplyRule::fromStored('mentioned')->describe(),
		);
	}

	public function testTheRuleIsBounded(): void
	{
		$this->expectException(InvalidArgumentException::class);

		// A list id is bounded at 64 chars and five parts survive at most;
		// together they can still overflow the whole-rule limit.
		$parts = [];
		for ($i = 0; $i < ReplyRule::MAX_PARTS; $i++) {
			$parts[] = 'list:' . str_repeat('1', 60) . $i;
		}
		ReplyRule::fromStored(implode(',', $parts));
	}
}
