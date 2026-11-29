<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The `interactionPolicy.canReply` clause: absent means no policy, present
 * but empty grants nothing, and the JSON round-trip must not lose either.
 */
final class RemoteReplyPolicyTest extends TestCase
{
	public function testAnObjectWithoutTheClauseHasNoPolicy(): void
	{
		self::assertNull(RemoteReplyPolicy::fromObject([]));
		self::assertNull(RemoteReplyPolicy::fromObject(['interactionPolicy' => []]));
		self::assertNull(RemoteReplyPolicy::fromObject(['interactionPolicy' => ['canReply' => 'yes']]));
	}

	public function testAPresentClauseWithNoGrantsStillIsAPolicy(): void
	{
		$policy = RemoteReplyPolicy::fromObject(['interactionPolicy' => ['canReply' => []]]);

		self::assertNotNull($policy);
		self::assertSame([], $policy->automaticApproval);
		self::assertSame([], $policy->manualApproval);
	}

	public function testEntriesAreReadFromStringsListsAndFiltered(): void
	{
		$policy = RemoteReplyPolicy::fromObject([
			'interactionPolicy' => [
				'canReply' => [
					'automaticApproval' => 'https://www.w3.org/ns/activitystreams#Public',
					'manualApproval' => ['https://remote.example/users/bob', '', 42],
				],
			],
		]);

		self::assertNotNull($policy);
		self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], $policy->automaticApproval);
		self::assertSame(['https://remote.example/users/bob'], $policy->manualApproval);
	}

	public function testTheJsonRoundTripKeepsBothLists(): void
	{
		$policy = new RemoteReplyPolicy(
			automaticApproval: ['https://remote.example/users/alice/followers'],
			manualApproval: ['https://remote.example/users/bob'],
		);

		$stored = RemoteReplyPolicy::fromJson($policy->toJson());

		self::assertNotNull($stored);
		self::assertSame($policy->automaticApproval, $stored->automaticApproval);
		self::assertSame($policy->manualApproval, $stored->manualApproval);
	}

	public function testEmptyJsonReadsAsNoPolicy(): void
	{
		self::assertNull(RemoteReplyPolicy::fromJson(null));
		self::assertNull(RemoteReplyPolicy::fromJson(''));
		self::assertNull(RemoteReplyPolicy::fromJson('not json'));
	}

	public function testTheEntryCountIsBounded(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new RemoteReplyPolicy(
			automaticApproval: array_fill(0, RemoteReplyPolicy::MAX_ENTRIES + 1, 'https://x.example/a'),
		);
	}
}
