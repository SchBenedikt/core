<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Protocol\Atproto\AtprotoThreadgate;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class AtprotoThreadgateTest extends TestCase
{
	private const POST_URI = 'at://did:plc:alice/app.bsky.feed.post/post1';

	public function testAnEveryoneRuleNeedsNoGate(): void
	{
		self::assertNull(AtprotoThreadgate::forPost($this->post(), self::POST_URI));
	}

	public function testThePlainPartsMapToTheirAllowRules(): void
	{
		$gate = AtprotoThreadgate::forPost($this->post(replyRule: 'followers,following,mentioned'), self::POST_URI);

		self::assertSame([
			'$type' => 'app.bsky.feed.threadgate',
			'post' => self::POST_URI,
			'allow' => [
				['$type' => 'app.bsky.feed.threadgate#followerRule'],
				['$type' => 'app.bsky.feed.threadgate#followingRule'],
				['$type' => 'app.bsky.feed.threadgate#mentionRule'],
			],
			'createdAt' => '2026-11-11T10:00:00Z',
		], $gate);
	}

	public function testNobodyClosesTheGate(): void
	{
		$gate = AtprotoThreadgate::forPost($this->post(replyRule: 'nobody'), self::POST_URI);

		self::assertSame([], $gate['allow']);
	}

	public function testAListPartHasNoThreadgateEquivalent(): void
	{
		// Core publishes no app.bsky.graph.list a remote gate could name, so the
		// part is dropped; a rule made only of lists closes the gate.
		$gate = AtprotoThreadgate::forPost($this->post(replyRule: 'followers,list:7'), self::POST_URI);

		self::assertSame([
			['$type' => 'app.bsky.feed.threadgate#followerRule'],
		], $gate['allow']);

		$closed = AtprotoThreadgate::forPost($this->post(replyRule: 'list:7'), self::POST_URI);
		self::assertSame([], $closed['allow']);
	}

	private function post(string $replyRule = 'everyone'): Post
	{
		return new Post(
			'post-1',
			'alice',
			'hello',
			Visibility::Public,
			Time::parse('2026-11-11T10:00:00Z'),
			replyRule: $replyRule,
		);
	}
}
