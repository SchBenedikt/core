<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\InMemoryPostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PdoPostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDelivery;
use AlohaSocial\Core\Domain\Federation\PostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDeliverySchema;
use AlohaSocial\Core\Domain\Federation\PostDeliveryState;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\TestDatabase;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * The post-delivery store.
 *
 * Its guarantees — record-once semantics, per-job outcome transitions and
 * retention pruning — are the same in both adapters, so they are asserted
 * against both. Setting ALOHASOCIAL_WRITE_TESTS_DSN to a PostgreSQL DSN
 * adds a third store on that driver, each in a private schema dropped
 * after the test.
 */
final class PostDeliveryRepositoryTest extends TestCase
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

	public function testARecordedDeliveryStartsWaitingAndIsFoundByJobAndPost(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', 'post-1', PostDeliveryState::Waiting));

			$found = $store->findByJobId('job-1');
			self::assertNotNull($found, $name);
			self::assertSame('post-1', $found->postId, $name);
			self::assertSame('post-1.example', $found->host, $name);
			self::assertSame(PostDeliveryState::Waiting, $found->state, $name);

			self::assertCount(1, $store->forPost('post-1'), $name);
			self::assertSame([], $store->forPost('post-2'), $name);
		}
	}

	public function testRecordingTheSameJobTwiceKeepsTheFirstState(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', 'post-1', PostDeliveryState::Waiting));
			$store->markDelivered('job-1', 1, $this->now()->modify('+1 minute'));

			$store->record($this->delivery('job-1', 'post-1', PostDeliveryState::Waiting));

			self::assertSame(PostDeliveryState::Delivered, $store->findByJobId('job-1')?->state, $name);
		}
	}

	public function testOutcomesAdvanceTheStateAndKeepTheError(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', 'post-1', PostDeliveryState::Waiting));

			$store->markSending('job-1', 1, $this->now());
			self::assertSame(PostDeliveryState::Sending, $store->findByJobId('job-1')?->state, $name);

			$store->markFailing('job-1', 2, 'peer said 500', $this->now()->modify('+1 minute'));
			$failed = $store->findByJobId('job-1');
			self::assertSame(PostDeliveryState::Failing, $failed?->state, $name);
			self::assertSame(2, $failed?->attempts, $name);
			self::assertSame('peer said 500', $failed?->lastError, $name);

			$store->markDelivered('job-1', 3, $this->now()->modify('+2 minutes'));
			$delivered = $store->findByJobId('job-1');
			self::assertSame(PostDeliveryState::Delivered, $delivered?->state, $name);
			self::assertSame(3, $delivered?->attempts, $name);
			self::assertSame('peer said 500', $delivered?->lastError, $name);
		}
	}

	public function testAnAbandonedDeliveryKeepsItsAttemptsAndError(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-1', 'post-1', PostDeliveryState::Waiting));
			$store->markFailing('job-1', 5, 'still broken', $this->now());
			$store->markAbandoned('job-1', null, $this->now()->modify('+1 minute'));

			$abandoned = $store->findByJobId('job-1');
			self::assertSame(PostDeliveryState::Abandoned, $abandoned?->state, $name);
			self::assertSame(5, $abandoned?->attempts, $name);
			self::assertSame('still broken', $abandoned?->lastError, $name);
		}
	}

	public function testTransitionsForUnknownJobsAreIgnored(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->markSending('missing', 1, $this->now());
			$store->markDelivered('missing', 1, $this->now());
			$store->markFailing('missing', 1, 'x', $this->now());
			$store->markAbandoned('missing', 'x', $this->now());

			self::assertNull($store->findByJobId('missing'), $name);
		}
	}

	public function testExpiredDeliveriesArePrunedOnTheNextRecord(): void
	{
		foreach ($this->stores() as $name => $store) {
			$old = $this->now()->modify('-' . (PostDeliveryRepository::RETENTION_SECONDS + 60) . ' seconds');
			$store->record(new PostDelivery(
				jobId: 'job-old',
				postId: 'post-1',
				inbox: 'https://post-1.example/inbox',
				host: 'post-1.example',
				state: PostDeliveryState::Delivered,
				attempts: 1,
				lastError: null,
				createdAt: $old,
				updatedAt: $old,
			));

			$store->record($this->delivery('job-new', 'post-1', PostDeliveryState::Waiting));

			self::assertNull($store->findByJobId('job-old'), $name);
			self::assertNotNull($store->findByJobId('job-new'), $name);
		}
	}

	public function testForPostReturnsOnlyThatPostsDeliveriesInOrder(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->record($this->delivery('job-2', 'post-1', PostDeliveryState::Waiting, $this->now()->modify('+2 minutes')));
			$store->record($this->delivery('job-1', 'post-1', PostDeliveryState::Waiting));
			$store->record($this->delivery('job-3', 'post-2', PostDeliveryState::Waiting));

			self::assertSame(
				['job-1', 'job-2'],
				array_map(static fn (PostDelivery $d): string => $d->jobId, $store->forPost('post-1')),
				$name,
			);
		}
	}

	/**
	 * @return array<string, PostDeliveryRepository>
	 */
	private function stores(): array
	{
		$stores = [
			'in-memory' => new InMemoryPostDeliveryRepository(),
		];

		$isolated = TestDatabase::dsnPdo();
		if ($isolated !== null) {
			$dsnConnection = new PdoConnection($isolated['pdo']);
			PostDeliverySchema::create($dsnConnection);
			$this->cleanup[] = [$isolated['pdo'], $isolated['schema']];
			$stores['pdo-dsn'] = new PdoPostDeliveryRepository($dsnConnection);
		}

		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		PostDeliverySchema::create($connection);
		$stores['sql'] = new PdoPostDeliveryRepository($connection);

		return $stores;
	}

	private function now(): DateTimeImmutable
	{
		return Time::parse('2026-11-11T10:00:00Z');
	}

	private function delivery(
		string $jobId,
		string $postId,
		PostDeliveryState $state,
		?DateTimeImmutable $at = null,
	): PostDelivery {
		$at ??= $this->now();

		return new PostDelivery(
			jobId: $jobId,
			postId: $postId,
			inbox: 'https://' . $postId . '.example/inbox',
			host: $postId . '.example',
			state: $state,
			attempts: 0,
			lastError: null,
			createdAt: $at,
			updatedAt: $at,
		);
	}
}
