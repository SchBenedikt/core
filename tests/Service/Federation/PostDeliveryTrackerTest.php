<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryPostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDelivery;
use AlohaSocial\Core\Domain\Federation\PostDeliveryState;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Federation\PostDeliveryTracker;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PostDeliveryTrackerTest extends TestCase
{
	public function testFailureReasonIsRedactedBeforeItIsStoredOnTheDelivery(): void
	{
		$deliveries = new InMemoryPostDeliveryRepository();
		$now = Time::parse('2026-11-15T12:00:00Z');
		$tracker = new PostDeliveryTracker(
			$deliveries,
			new FrozenClock($now),
		);
		$deliveries->record(new PostDelivery(
			jobId: 'job-1',
			postId: 'post-1',
			inbox: 'https://remote.example/inbox',
			host: 'remote.example',
			state: PostDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $now,
			updatedAt: $now,
		));
		$job = new Job('job-1', 'federation.deliver', [], $now);

		$tracker->failed($job, new RuntimeException(
			'POST https://user:hunter2@remote.example/inbox?token=abc123 Authorization: Bearer sekret-token',
		));

		$delivery = $deliveries->findByJobId('job-1');
		self::assertNotNull($delivery);
		self::assertStringNotContainsString('hunter2', (string) $delivery->lastError);
		self::assertStringNotContainsString('abc123', (string) $delivery->lastError);
		self::assertStringNotContainsString('sekret-token', (string) $delivery->lastError);
		self::assertStringContainsString('https://remote.example/inbox', (string) $delivery->lastError);
	}
}
