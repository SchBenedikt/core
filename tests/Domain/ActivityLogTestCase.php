<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * The replay behaviour every ActivityLog implementation has to share.
 */
abstract class ActivityLogTestCase extends TestCase
{
	abstract protected function log(): ActivityLog;

	public function testTheSameActivityIsOnlyClaimedOnce(): void
	{
		$log = $this->log();
		$now = Time::parse('2026-11-11T10:00:00Z');

		self::assertTrue($log->claim('activity-1', $now));
		self::assertFalse($log->claim('activity-1', $now->modify('+1 second')));
		self::assertTrue($log->claim('activity-2', $now));
	}

	public function testAllClaimsListsHeldClaimsOldestFirst(): void
	{
		$log = $this->log();
		self::assertSame([], $log->allClaims());

		$now = Time::parse('2026-11-11T10:00:00Z');
		$log->claim('activity-2', $now->modify('+1 hour'));
		$log->claim('activity-1', $now);

		$claims = $log->allClaims();
		self::assertCount(2, $claims);
		self::assertSame('activity-1', $claims[0]['activity_id']);
		self::assertSame('2026-11-11T10:00:00Z', $claims[0]['seen_at']->format('Y-m-d\TH:i:s\Z'));
		self::assertSame('activity-2', $claims[1]['activity_id']);

		$log->release('activity-1');
		self::assertSame(['activity-2'], array_map(static fn (array $c): string => $c['activity_id'], $log->allClaims()));
	}

	public function testAReleasedClaimCanBeTakenAgain(): void
	{
		$log = $this->log();
		$now = Time::parse('2026-11-11T10:00:00Z');

		self::assertTrue($log->claim('activity-1', $now));
		$log->release('activity-1');

		self::assertTrue($log->claim('activity-1', $now));
	}

	public function testAnExpiredClaimDoesNotBlockForever(): void
	{
		$log = $this->log();
		$now = Time::parse('2026-11-11T10:00:00Z');

		self::assertTrue($log->claim('activity-1', $now));
		self::assertTrue(
			$log->claim(
				'activity-1',
				$now->modify('+' . (InMemoryActivityLog::RETENTION_SECONDS + 1) . ' seconds'),
			),
		);
	}

	public function testThePayloadDigestSurvivesWithTheClaim(): void
	{
		$log = $this->log();
		$now = Time::parse('2026-11-11T10:00:00Z');

		self::assertNull($log->digest('activity-1'));
		self::assertTrue($log->claim('activity-1', $now, 'digest-a'));
		self::assertSame('digest-a', $log->digest('activity-1'));

		// A refused duplicate claim never overwrites the stored digest.
		self::assertFalse($log->claim('activity-1', $now->modify('+1 second'), 'digest-b'));
		self::assertSame('digest-a', $log->digest('activity-1'));

		$log->release('activity-1');
		self::assertNull($log->digest('activity-1'));
	}
}
