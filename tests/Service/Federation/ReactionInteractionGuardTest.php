<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Service\Federation\ReactionInteractionGuard;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The dispatch-time freshness rule for outbound interactions.
 *
 * The scenarios mirror a like→undo→like sequence: whichever job runs late
 * must not resurrect or erase a lifecycle the account already replaced.
 */
final class ReactionInteractionGuardTest extends TestCase
{
	private const USER = 'alice';

	private const OBJECT = 'https://remote.example/posts/42';

	private InMemoryReactionRepository $reactions;

	private ReactionInteractionGuard $guard;

	protected function setUp(): void
	{
		$this->reactions = new InMemoryReactionRepository();
		$this->guard = new ReactionInteractionGuard($this->reactions);
	}

	public function testAnAddIsCurrentWhileItsLifecycleIsStored(): void
	{
		$this->store('activity-1');

		self::assertTrue($this->guard->isCurrent($this->descriptor('activity-1', 'add')));
	}

	public function testAnAddIsStaleWhenTheReactionWasUndone(): void
	{
		self::assertFalse($this->guard->isCurrent($this->descriptor('activity-1', 'add')));
	}

	public function testAnAddIsStaleWhenALaterLifecycleReplacedIt(): void
	{
		// Like→Undo→Like: the stored row carries the second lifecycle's id.
		$this->store('activity-2');

		self::assertFalse($this->guard->isCurrent($this->descriptor('activity-1', 'add')));
	}

	public function testAnUndoIsCurrentOnceTheReactionIsGone(): void
	{
		self::assertTrue($this->guard->isCurrent($this->descriptor('activity-1', 'undo')));
	}

	public function testAnUndoIsStaleWhenANewerReactionExists(): void
	{
		$this->store('activity-2');

		self::assertFalse($this->guard->isCurrent($this->descriptor('activity-1', 'undo')));
	}

	public function testEmojiReactionsAreGuardedByTheirEmoji(): void
	{
		$this->store('activity-1', 'emoji', '🎉');

		self::assertTrue($this->guard->isCurrent($this->descriptor('activity-1', 'add', 'emoji', '🎉')));
		self::assertFalse($this->guard->isCurrent($this->descriptor('activity-1', 'add', 'emoji', '🔥')));
	}

	public function testAMalformedDescriptorIsTerminal(): void
	{
		$this->expectException(InvalidJobPayloadException::class);
		$this->guard->isCurrent(['subject_id' => self::USER]);
	}

	public function testALikeGuardCannotCarryAnEmoji(): void
	{
		$this->expectException(InvalidJobPayloadException::class);
		$this->guard->isCurrent($this->descriptor('activity-1', 'add', 'like', '🎉'));
	}

	/**
	 * @param array<string, mixed> $descriptor
	 */
	private function descriptor(
		string $activityId,
		string $operation,
		string $kind = 'like',
		?string $emoji = null,
	): array {
		return [
			'subject_id' => self::USER,
			'object_id' => self::OBJECT,
			'kind' => $kind,
			'emoji' => $emoji,
			'activity_id' => $activityId,
			'operation' => $operation,
		];
	}

	private function store(string $activityId, string $kind = 'like', ?string $emoji = null): void
	{
		$this->reactions->insert(new Reaction(
			direction: ReactionDirection::Out,
			subjectId: self::USER,
			objectId: self::OBJECT,
			localPostId: null,
			kind: ReactionKind::from($kind),
			emoji: $emoji,
			iconUrl: null,
			activityId: $activityId,
			createdAt: Time::parse('2026-11-13T12:00:00Z'),
		));
	}
}
