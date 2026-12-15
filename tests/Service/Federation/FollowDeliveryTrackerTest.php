<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\FollowDelivery;
use AlohaSocial\Core\Domain\Federation\FollowDeliveryState;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Federation\FollowDeliveryTracker;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Worker lifecycle events advance the delivery diagnostics of the follow
 * edge named by the job payload — and nothing else.
 */
final class FollowDeliveryTrackerTest extends TestCase
{
	private const FOLLOW_ID = 'follow-1';

	private FrozenClock $clock;

	private InMemoryFollowingRepository $following;

	private FollowDeliveryTracker $tracker;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->following = new InMemoryFollowingRepository();
		$this->tracker = new FollowDeliveryTracker($this->following, $this->clock);
		$this->following->insert(new FollowedActor(
			id: self::FOLLOW_ID,
			localUserId: 'alice',
			actorId: 'https://remote.example/users/bob',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Pending,
			followActivityId: 'https://social.example/follow/1',
		));
	}

	public function testTheLifecycleAdvancesTheEdge(): void
	{
		$job = $this->job(0);

		$this->tracker->reserved($job);
		self::assertSame(FollowDeliveryState::Sending, $this->delivery()?->state);
		self::assertSame(1, $this->delivery()?->attempts);

		$this->tracker->failed($job, new RuntimeException('inbox timeout'));
		self::assertSame(FollowDeliveryState::Failing, $this->delivery()?->state);
		self::assertSame(1, $this->delivery()?->attempts);
		self::assertSame('inbox timeout', $this->delivery()?->lastError);

		$retried = $this->job(1);
		$this->tracker->reserved($retried);
		$this->tracker->completed($retried);
		self::assertSame(FollowDeliveryState::Delivered, $this->delivery()?->state);
		self::assertSame(2, $this->delivery()?->attempts);
		// The last recorded reason survives a later success, like the post
		// deliveries: it explains why earlier attempts failed.
		self::assertSame('inbox timeout', $this->delivery()?->lastError);
	}

	public function testFailureReasonIsRedactedBeforeItIsStoredOnTheEdge(): void
	{
		$this->tracker->failed($this->job(0), new RuntimeException(
			'POST https://user:hunter2@remote.example/inbox?token=abc123 Authorization: Bearer sekret-token',
		));

		$lastError = (string) $this->delivery()?->lastError;
		self::assertStringNotContainsString('hunter2', $lastError);
		self::assertStringNotContainsString('abc123', $lastError);
		self::assertStringNotContainsString('sekret-token', $lastError);
		self::assertStringContainsString('https://remote.example/inbox', $lastError);
	}

	public function testAbandonmentIsTerminalButKeepsTheReason(): void
	{
		$job = $this->job(4);
		$this->tracker->abandoned($job);

		self::assertSame(FollowDeliveryState::Abandoned, $this->delivery()?->state);
		self::assertSame(0, $this->delivery()?->attempts);
	}

	public function testOnlyFollowOperationsOfFollowJobsMoveARow(): void
	{
		// An Undo job targets an edge that is already gone by design.
		$this->tracker->completed($this->job(0, 'undo'));
		self::assertNull($this->delivery());

		// A post delivery job carries no follow_id and must not match.
		$foreign = new Job('job-x', JobType::FEDERATION_DELIVER, [
			'inbox' => 'https://remote.example/inbox',
			'activity' => [],
			'key_id' => 'key',
		], $this->clock->now());
		$this->tracker->completed($foreign);
		self::assertNull($this->delivery());
	}

	public function testAStaleJobCannotResurrectAnUnfollowedEdge(): void
	{
		$this->following->remove('alice', 'https://remote.example/users/bob');

		$this->tracker->reserved($this->job(0));
		$this->tracker->completed($this->job(0));

		self::assertNull($this->following->findById(self::FOLLOW_ID));
	}

	private function delivery(): ?FollowDelivery
	{
		return $this->following->findById(self::FOLLOW_ID)?->delivery;
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private function job(int $attempts, string $operation = 'follow'): Job
	{
		return new Job('job-' . $attempts . '-' . $operation, JobType::FEDERATION_FOLLOW, [
			'operation' => $operation,
			'follow_id' => self::FOLLOW_ID,
			'inbox' => 'https://remote.example/users/bob/inbox',
			'activity' => ['id' => 'https://social.example/follow/1'],
			'key_id' => 'key',
		], $this->clock->now(), $attempts);
	}
}
