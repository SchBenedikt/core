<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\FollowDeliveryState;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\Federation\FederationDeliveryHandler;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\FollowRetryNotAllowedException;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The owner-facing retry of an abandoned follow delivery.
 *
 * Transport state and relationship state are separate: a pending edge
 * whose Follow never reached the inbox can be sent again with the same
 * logical activity, while an edge that is queued, delivered or already
 * decided must refuse a duplicate attempt. Part of #158.
 */
final class FollowingRetryTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private FrozenClock $clock;

	private PdoConnection $connection;

	private PdoFollowingRepository $following;

	private InMemoryJobQueue $queue;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->connection = new PdoConnection(new PDO('sqlite::memory:'));
		FollowingSchema::create($this->connection);
		$this->following = new PdoFollowingRepository($this->connection);
		$this->queue = new InMemoryJobQueue($this->clock, new RandomIdGenerator());
	}

	public function testAnAbandonedDeliveryCanBeRetriedWithTheSameActivity(): void
	{
		$service = $this->service();
		$result = $service->follow('alice', self::ACTOR, self::INBOX);
		$followed = $result->followed;
		$activityId = $followed->followActivityId;
		self::assertNotNull($activityId);

		$this->abandon($followed->id);
		self::assertSame(1, $this->queue->pendingCount());

		$retried = $service->retryFollow('alice', $followed->id);

		self::assertNotNull($retried);
		self::assertFalse($retried->created);
		self::assertSame($followed->id, $retried->followed->id);
		self::assertSame($activityId, $retried->followed->followActivityId);
		self::assertSame(2, $this->queue->pendingCount());

		$delivery = $this->following->findById($followed->id)?->delivery;
		self::assertNotNull($delivery);
		self::assertSame(FollowDeliveryState::Waiting, $delivery->state);
		self::assertSame(0, $delivery->attempts);
	}

	public function testRetryIsRefusedWhileTheDeliveryIsStillActive(): void
	{
		$service = $this->service();
		$followed = $service->follow('alice', self::ACTOR, self::INBOX)->followed;

		// Waiting: the queued job has not run yet.
		$this->expectException(FollowRetryNotAllowedException::class);
		$service->retryFollow('alice', $followed->id);
	}

	public function testRetryIsRefusedForADeliveredAwaitingDecisionEdge(): void
	{
		$service = $this->service();
		$followed = $service->follow('alice', self::ACTOR, self::INBOX)->followed;

		$this->following->updateDelivery(
			$followed->id,
			FollowDeliveryState::Delivered,
			1,
			null,
			$this->clock->now(),
		);

		$this->expectException(FollowRetryNotAllowedException::class);
		$service->retryFollow('alice', $followed->id);
	}

	public function testRetryIsRefusedOnceTheRemoteActorDecided(): void
	{
		$service = $this->service();
		$followed = $service->follow('alice', self::ACTOR, self::INBOX)->followed;
		$this->abandon($followed->id);

		self::assertTrue($service->respondToFollow(
			(string) $followed->followActivityId,
			self::ACTOR,
			FollowState::Accepted,
		));

		$this->expectException(FollowRetryNotAllowedException::class);
		$service->retryFollow('alice', $followed->id);
	}

	public function testRetryAnswersNullForAForeignOrMissingEdge(): void
	{
		$service = $this->service();
		$followed = $service->follow('alice', self::ACTOR, self::INBOX)->followed;
		$this->abandon($followed->id);

		self::assertNull($service->retryFollow('carol', $followed->id));
		self::assertNull($service->retryFollow('alice', 'missing'));
	}

	public function testIsRetryableOnlyForPendingAbandonedOrUnrecordedEdges(): void
	{
		$service = $this->service();
		$followed = $service->follow('alice', self::ACTOR, self::INBOX)->followed;

		self::assertFalse($service->isRetryable($followed));

		$this->abandon($followed->id);
		$abandoned = $this->following->findById($followed->id);
		self::assertNotNull($abandoned);
		self::assertTrue($service->isRetryable($abandoned));

		// An edge whose delivery was never recorded, as on rows from before
		// diagnostics existed, is retryable while still pending.
		$legacy = $followed->withDelivery(null);
		self::assertTrue($service->isRetryable($legacy));
	}

	private function abandon(string $followId): void
	{
		$this->following->updateDelivery(
			$followId,
			FollowDeliveryState::Abandoned,
			null,
			'job dead-lettered',
			$this->clock->now(),
		);
	}

	private function service(): FollowingService
	{
		return new FollowingService(
			following: $this->following,
			clock: $this->clock,
			ids: new RandomIdGenerator(),
			activities: new ActivityFactory(new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			])),
			delivery: new FederationDeliveryHandler(
				new FakeHttpClient(),
				RsaKeyPair::generate(),
				$this->clock,
				new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			),
			queue: $this->queue,
			transactions: $this->connection,
		);
	}
}
