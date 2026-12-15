<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDelivery;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Federation\InteractionDeliveryTracker;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Worker lifecycle events advance the interaction-delivery store — and
 * nothing else. A job whose id was never recorded costs one indexed miss.
 */
final class InteractionDeliveryTrackerTest extends TestCase
{
	private const JOB = 'job-1';

	private FrozenClock $clock;

	private InMemoryInteractionDeliveryRepository $deliveries;

	private InteractionDeliveryTracker $tracker;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->deliveries = new InMemoryInteractionDeliveryRepository();
		$this->tracker = new InteractionDeliveryTracker($this->deliveries, $this->clock);
		$this->deliveries->record(new InteractionDelivery(
			jobId: self::JOB,
			subjectId: 'alice',
			actorId: 'https://remote.example/actors/bob',
			objectId: 'https://remote.example/posts/1',
			activityId: 'https://localhost:8080/users/alice/likes/1',
			activityType: 'Like',
			inbox: 'https://remote.example/inbox',
			host: 'remote.example',
			state: InteractionDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $this->clock->now(),
			updatedAt: $this->clock->now(),
		));
	}

	public function testTheLifecycleAdvancesTheDelivery(): void
	{
		$job = $this->job(0);

		$this->tracker->reserved($job);
		self::assertSame(InteractionDeliveryState::Sending, $this->stored()?->state);
		self::assertSame(1, $this->stored()?->attempts);

		$this->tracker->failed($job, new RuntimeException('inbox timeout'));
		self::assertSame(InteractionDeliveryState::Failing, $this->stored()?->state);
		self::assertSame('inbox timeout', $this->stored()?->lastError);

		$retried = $this->job(1);
		$this->tracker->reserved($retried);
		$this->tracker->completed($retried);
		self::assertSame(InteractionDeliveryState::Delivered, $this->stored()?->state);
		self::assertSame(2, $this->stored()?->attempts);
		// The last recorded reason survives a later success: it explains why
		// earlier attempts failed.
		self::assertSame('inbox timeout', $this->stored()?->lastError);
	}

	public function testAbandonmentIsTerminal(): void
	{
		$this->tracker->abandoned($this->job(4));

		self::assertSame(InteractionDeliveryState::Abandoned, $this->stored()?->state);
	}

	public function testADroppedDeliveryIsNotRelabelledByTheCompletionEvent(): void
	{
		$this->deliveries->markDropped(self::JOB, 'subject_blocked_actor', $this->clock->now());

		$this->tracker->completed($this->job(0));

		self::assertSame(InteractionDeliveryState::Dropped, $this->stored()?->state);
		self::assertSame('subject_blocked_actor', $this->stored()?->lastError);
	}

	public function testJobsWithoutARecordedDeliveryMoveNothing(): void
	{
		$foreign = new Job('job-x', JobType::FEDERATION_DELIVER, [
			'inbox' => 'https://remote.example/inbox',
			'activity' => [],
			'key_id' => 'key',
		], $this->clock->now());

		$this->tracker->reserved($foreign);
		$this->tracker->completed($foreign);

		self::assertNull($this->deliveries->findByJobId('job-x'));
		// The recorded job is untouched by the foreign events.
		self::assertSame(InteractionDeliveryState::Waiting, $this->stored()?->state);
	}

	public function testFailureReasonIsRedactedBeforeItIsStoredOnTheDelivery(): void
	{
		$this->tracker->failed($this->job(0), new RuntimeException(
			'POST https://user:hunter2@remote.example/inbox?token=abc123 Authorization: Bearer sekret-token',
		));

		$lastError = (string) $this->stored()?->lastError;
		self::assertStringNotContainsString('hunter2', $lastError);
		self::assertStringNotContainsString('abc123', $lastError);
		self::assertStringNotContainsString('sekret-token', $lastError);
		self::assertStringContainsString('https://remote.example/inbox', $lastError);
	}

	private function stored(): ?InteractionDelivery
	{
		return $this->deliveries->findByJobId(self::JOB);
	}

	private function job(int $attempts): Job
	{
		return new Job(self::JOB, JobType::FEDERATION_DELIVER, [
			'inbox' => 'https://remote.example/inbox',
			'activity' => ['id' => 'https://localhost:8080/like/1'],
			'key_id' => 'key',
		], $this->clock->now(), $attempts);
	}
}
