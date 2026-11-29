<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDelivery;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDeliverySchema;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Domain\Federation\PdoInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDeliveryRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDO;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * The interaction-delivery store.
 *
 * Its guarantees — record-once semantics, per-job outcome transitions, the
 * terminal `dropped` state and retention pruning — are the same in both
 * adapters, so they are asserted against both. Setting
 * ALOHASOCIAL_WRITE_TESTS_DSN to a PostgreSQL DSN adds a third store on
 * that driver, each in a private schema dropped after the test.
 */
final class InteractionDeliveryRepositoryTest extends TestCase
{
	/** @var list<array{PDO, ?string}> pdo handles and schemas to drop */
	private array $cleanup = [];

	protected function tearDown(): void
	{
		foreach ($this->cleanup as [$pdo, $schema]) {
			if ($schema !== null) {
				TestDatabase::dropSchema($pdo, $schema);
			}
		}
		$this->cleanup = [];
	}

	public function testARecordedDeliveryStartsWaitingAndIsFoundByJobId(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));

			$found = $store->findByJobId('job-1');
			self::assertNotNull($found, $name);
			self::assertSame('alice', $found->subjectId, $name);
			self::assertSame('https://remote.example/actors/bob', $found->actorId, $name);
			self::assertSame('Like', $found->activityType, $name);
			self::assertSame('remote.example', $found->host, $name);
			self::assertSame(InteractionDeliveryState::Waiting, $found->state, $name);

			self::assertNull($store->findByJobId('job-2'), $name);
		}
	}

	public function testRecordingTheSameJobTwiceKeepsTheFirstState(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));
			$store->markDelivered('job-1', 1, $this->now()->modify('+1 minute'));

			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));

			self::assertSame(InteractionDeliveryState::Delivered, $store->findByJobId('job-1')?->state, $name);
		}
	}

	public function testOutcomesAdvanceTheStateAndKeepTheError(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));

			$store->markSending('job-1', 1, $this->now());
			self::assertSame(InteractionDeliveryState::Sending, $store->findByJobId('job-1')?->state, $name);

			$store->markFailing('job-1', 2, 'peer said 500', $this->now()->modify('+1 minute'));
			$failed = $store->findByJobId('job-1');
			self::assertSame(InteractionDeliveryState::Failing, $failed?->state, $name);
			self::assertSame(2, $failed?->attempts, $name);
			self::assertSame('peer said 500', $failed?->lastError, $name);

			$store->markDelivered('job-1', 3, $this->now()->modify('+2 minutes'));
			$delivered = $store->findByJobId('job-1');
			self::assertSame(InteractionDeliveryState::Delivered, $delivered?->state, $name);
			self::assertSame(3, $delivered?->attempts, $name);
			self::assertSame('peer said 500', $delivered?->lastError, $name);
		}
	}

	public function testAnAbandonedDeliveryKeepsItsAttemptsAndError(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));
			$store->markFailing('job-1', 5, 'still broken', $this->now());
			$store->markAbandoned('job-1', null, $this->now()->modify('+1 minute'));

			$abandoned = $store->findByJobId('job-1');
			self::assertSame(InteractionDeliveryState::Abandoned, $abandoned?->state, $name);
			self::assertSame(5, $abandoned?->attempts, $name);
			self::assertSame('still broken', $abandoned?->lastError, $name);
		}
	}

	public function testADroppedDeliveryKeepsItsPolicyReasonAndStaysTerminal(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));
			$store->markDropped('job-1', 'subject_blocked_actor', $this->now());

			$dropped = $store->findByJobId('job-1');
			self::assertSame(InteractionDeliveryState::Dropped, $dropped?->state, $name);
			self::assertSame('subject_blocked_actor', $dropped?->lastError, $name);

			// The worker still reports the completed job; the deliberate
			// drop must not be relabelled as delivered or abandoned.
			$store->markDelivered('job-1', 1, $this->now()->modify('+1 minute'));
			$store->markAbandoned('job-1', null, $this->now()->modify('+2 minutes'));
			$store->markFailing('job-1', 2, 'late failure', $this->now()->modify('+3 minutes'));

			$after = $store->findByJobId('job-1');
			self::assertSame(InteractionDeliveryState::Dropped, $after?->state, $name);
			self::assertSame('subject_blocked_actor', $after?->lastError, $name);
		}
	}

	public function testMarkWaitingResetsTheOutcomeForAnOperatorRetry(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));
			$store->markFailing('job-1', 5, 'still broken', $this->now());
			$store->markAbandoned('job-1', 'gave up', $this->now()->modify('+1 minute'));

			$store->markWaiting('job-1', $this->now()->modify('+2 minutes'));

			$waiting = $store->findByJobId('job-1');
			self::assertSame(InteractionDeliveryState::Waiting, $waiting?->state, $name);
			self::assertSame(0, $waiting?->attempts, $name);
			self::assertNull($waiting?->lastError, $name);
		}
	}

	public function testForSubjectListsOnlyTheAccountsDeliveriesNewestFirst(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting, $this->now()));
			$store->record($this->delivery('job-2', InteractionDeliveryState::Waiting, $this->now()->modify('+1 minute')));
			$store->record($this->delivery('job-3', InteractionDeliveryState::Waiting, $this->now()->modify('+2 minutes')));
			$store->record(new InteractionDelivery(
				jobId: 'job-other',
				subjectId: 'bob',
				actorId: 'https://remote.example/actors/bob',
				objectId: 'https://remote.example/posts/1',
				activityId: 'https://localhost:8080/users/bob/likes/1',
				activityType: 'Like',
				inbox: 'https://remote.example/inbox',
				host: 'remote.example',
				state: InteractionDeliveryState::Abandoned,
				attempts: 5,
				lastError: 'gave up',
				createdAt: $this->now()->modify('+3 minutes'),
				updatedAt: $this->now()->modify('+3 minutes'),
			));

			// A later transition makes job-1 the most recently touched.
			$store->markFailing('job-1', 2, 'peer said 500', $this->now()->modify('+4 minutes'));

			$listed = $store->forSubject('alice', null, 10);

			self::assertSame(['job-1', 'job-3', 'job-2'], array_map(
				static fn (InteractionDelivery $delivery): string => $delivery->jobId,
				$listed,
			), $name);
		}
	}

	public function testForSubjectNarrowsToOneStateAndHonoursTheLimit(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', InteractionDeliveryState::Waiting));
			$store->record($this->delivery('job-2', InteractionDeliveryState::Waiting, $this->now()->modify('+1 minute')));
			$store->record($this->delivery('job-3', InteractionDeliveryState::Waiting, $this->now()->modify('+2 minutes')));
			$store->markAbandoned('job-2', 'gave up', $this->now()->modify('+3 minutes'));

			$abandoned = $store->forSubject('alice', InteractionDeliveryState::Abandoned, 10);
			self::assertSame(['job-2'], array_map(
				static fn (InteractionDelivery $delivery): string => $delivery->jobId,
				$abandoned,
			), $name);

			$limited = $store->forSubject('alice', null, 2);
			self::assertCount(2, $limited, $name);
			self::assertSame('job-2', $limited[0]->jobId, $name);
			self::assertSame('job-3', $limited[1]->jobId, $name);

			self::assertSame([], $store->forSubject('carol', null, 10), $name);
		}
	}

	public function testTransitionsForUnknownJobsAreIgnored(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->markSending('missing', 1, $this->now());
			$store->markDelivered('missing', 1, $this->now());
			$store->markFailing('missing', 1, 'x', $this->now());
			$store->markAbandoned('missing', 'x', $this->now());
			$store->markDropped('missing', 'x', $this->now());
			$store->markWaiting('missing', $this->now());

			self::assertNull($store->findByJobId('missing'), $name);
		}
	}

	public function testExpiredDeliveriesArePrunedOnTheNextRecord(): void
	{
		foreach ($this->stores() as $name => $store) {
			$old = $this->now()->modify('-' . (InteractionDeliveryRepository::RETENTION_SECONDS + 60) . ' seconds');
			$store->record(new InteractionDelivery(
				jobId: 'job-old',
				subjectId: 'alice',
				actorId: 'https://remote.example/actors/bob',
				objectId: 'https://remote.example/posts/1',
				activityId: 'https://localhost:8080/users/alice/likes/1',
				activityType: 'Like',
				inbox: 'https://remote.example/inbox',
				host: 'remote.example',
				state: InteractionDeliveryState::Delivered,
				attempts: 1,
				lastError: null,
				createdAt: $old,
				updatedAt: $old,
			));

			$store->record($this->delivery('job-new', InteractionDeliveryState::Waiting));

			self::assertNull($store->findByJobId('job-old'), $name);
			self::assertNotNull($store->findByJobId('job-new'), $name);
		}
	}

	/**
	 * @return array<string, InteractionDeliveryRepository>
	 */
	private function stores(): array
	{
		$stores = [
			'in-memory' => new InMemoryInteractionDeliveryRepository(),
		];

		$isolated = TestDatabase::dsnPdo();
		if ($isolated !== null) {
			$dsnConnection = new PdoConnection($isolated['pdo']);
			InteractionDeliverySchema::create($dsnConnection);
			$this->cleanup[] = [$isolated['pdo'], $isolated['schema']];
			$stores['pdo-dsn'] = new PdoInteractionDeliveryRepository($dsnConnection);
		}

		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		InteractionDeliverySchema::create($connection);
		$stores['sql'] = new PdoInteractionDeliveryRepository($connection);

		return $stores;
	}

	private function now(): DateTimeImmutable
	{
		return Time::parse('2026-11-11T10:00:00Z');
	}

	private function delivery(
		string $jobId,
		InteractionDeliveryState $state,
		?DateTimeImmutable $at = null,
	): InteractionDelivery {
		$at ??= $this->now();

		return new InteractionDelivery(
			jobId: $jobId,
			subjectId: 'alice',
			actorId: 'https://remote.example/actors/bob',
			objectId: 'https://remote.example/posts/1',
			activityId: 'https://localhost:8080/users/alice/likes/1',
			activityType: 'Like',
			inbox: 'https://remote.example/inbox',
			host: 'remote.example',
			state: $state,
			attempts: 0,
			lastError: null,
			createdAt: $at,
			updatedAt: $at,
		);
	}
}
