<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Service\Federation\BlockPolicyGuard;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The dispatch-time block re-check.
 *
 * The enqueue path already refuses interactions across a block; this guard
 * is what makes a block created while the job waited in the queue still win.
 */
final class BlockPolicyGuardTest extends TestCase
{
	private const USER = 'alice';

	private const ACTOR = 'https://remote.example/actors/bob';

	private InMemoryBlockRepository $blocks;

	private InMemoryInboundBlockRepository $inboundBlocks;

	private BlockPolicyGuard $guard;

	protected function setUp(): void
	{
		$this->blocks = new InMemoryBlockRepository();
		$this->inboundBlocks = new InMemoryInboundBlockRepository();
		$this->guard = new BlockPolicyGuard($this->blocks, $this->inboundBlocks);
	}

	public function testAClearPairDelivers(): void
	{
		self::assertNull($this->guard->dropReason($this->descriptor()));
	}

	public function testTheSubjectsOwnBlockDropsTheDelivery(): void
	{
		$this->blocks->insert(new Block(
			id: 'block-1',
			localUserId: self::USER,
			actorId: self::ACTOR,
			blockedAt: Time::parse('2026-11-13T12:00:00Z'),
		));

		self::assertSame('subject_blocked_actor', $this->guard->dropReason($this->descriptor()));
	}

	public function testTheActorsInboundBlockDropsTheDelivery(): void
	{
		$this->inboundBlocks->block(self::USER, self::ACTOR, 'https://remote.example/activities/9');

		self::assertSame('actor_blocked_subject', $this->guard->dropReason($this->descriptor()));
	}

	public function testABlockOnAnotherPairDoesNotDrop(): void
	{
		$this->blocks->insert(new Block(
			id: 'block-1',
			localUserId: 'carol',
			actorId: self::ACTOR,
			blockedAt: Time::parse('2026-11-13T12:00:00Z'),
		));
		$this->inboundBlocks->block('carol', self::ACTOR, 'https://remote.example/activities/9');

		self::assertNull($this->guard->dropReason($this->descriptor()));
	}

	public function testAMalformedDescriptorIsTerminal(): void
	{
		$this->expectException(InvalidJobPayloadException::class);
		$this->guard->dropReason(['subject_id' => self::USER]);
	}

	/**
	 * @return array<string, string>
	 */
	private function descriptor(): array
	{
		return [
			'subject_id' => self::USER,
			'actor_id' => self::ACTOR,
		];
	}
}
