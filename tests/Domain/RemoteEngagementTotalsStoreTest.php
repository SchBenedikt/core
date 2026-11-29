<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\PdoRemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotals;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsSchema;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsStore;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The bounded cache of peer-reported engagement totals.
 *
 * Both adapters must answer the same: a totals lookup by object id, a
 * replace on put, expiry and the row cap enforced on write. The contract is
 * asserted against both so they stay interchangeable.
 */
final class RemoteEngagementTotalsStoreTest extends TestCase
{
	private const NOW = '2026-11-29T10:00:00Z';

	private const OBJECT = 'https://peer.example/statuses/42';

	public function testStoredTotalsAreFoundByObjectId(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new RemoteEngagementTotals(
				objectId: self::OBJECT,
				likes: 7,
				boosts: 3,
				fetchedAt: $this->now(),
			));

			$found = $store->find(self::OBJECT);

			self::assertNotNull($found, $name);
			self::assertSame(self::OBJECT, $found->objectId, $name);
			self::assertSame(7, $found->likes, $name);
			self::assertSame(3, $found->boosts, $name);
			self::assertSame(Time::format($this->now()), Time::format($found->fetchedAt), $name);
		}
	}

	public function testFindManyReturnsOnlyKnownObjects(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new RemoteEngagementTotals(
				objectId: 'https://peer.example/statuses/a',
				likes: 2,
				boosts: 1,
				fetchedAt: $this->now(),
			));
			$store->put(new RemoteEngagementTotals(
				objectId: 'https://peer.example/statuses/b',
				likes: null,
				boosts: 4,
				fetchedAt: $this->now(),
			));

			$found = $store->findMany([
				'https://peer.example/statuses/a',
				'https://peer.example/statuses/b',
				'https://peer.example/statuses/missing',
				'',
			]);

			self::assertCount(2, $found, $name);
			self::assertSame(2, $found['https://peer.example/statuses/a']->likes, $name);
			self::assertSame(4, $found['https://peer.example/statuses/b']->boosts, $name);
			self::assertArrayNotHasKey('https://peer.example/statuses/missing', $found, $name);
		}
	}

	public function testAnUnknownObjectIsNull(): void
	{
		foreach ($this->stores() as $name => $store) {
			self::assertNull($store->find('https://peer.example/statuses/999'), $name);
			self::assertNull($store->find('  '), $name);
		}
	}

	public function testUnknownCountsStayUnknown(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new RemoteEngagementTotals(
				objectId: self::OBJECT,
				likes: null,
				boosts: null,
				fetchedAt: $this->now(),
			));

			$found = $store->find(self::OBJECT);

			self::assertNotNull($found, $name);
			self::assertNull($found->likes, $name);
			self::assertNull($found->boosts, $name);
		}
	}

	public function testAPutReplacesTheEarlierTotals(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new RemoteEngagementTotals(self::OBJECT, 1, 1, $this->now()));
			$store->put(new RemoteEngagementTotals(
				self::OBJECT,
				likes: 9,
				boosts: null,
				fetchedAt: $this->now()->modify('+1 hour'),
			));

			$found = $store->find(self::OBJECT);

			self::assertNotNull($found, $name);
			self::assertSame(9, $found->likes, $name);
			self::assertNull($found->boosts, $name);
			self::assertSame(
				Time::format($this->now()->modify('+1 hour')),
				Time::format($found->fetchedAt),
				$name,
			);
		}
	}

	public function testAnExpiredEntryIsPrunedOnWrite(): void
	{
		foreach ($this->stores() as $name => $store) {
			$old = $this->now()->modify('-' . (RemoteEngagementTotalsStore::TTL_SECONDS + 60) . ' seconds');
			$store->put(new RemoteEngagementTotals('https://peer.example/statuses/1', 1, 1, $old));
			$store->put(new RemoteEngagementTotals('https://peer.example/statuses/2', 1, 1, $this->now()));

			self::assertNull($store->find('https://peer.example/statuses/1'), $name);
			self::assertNotNull($store->find('https://peer.example/statuses/2'), $name);
		}
	}

	public function testTheStoreEvictsTheOldestEntriesBeyondItsCap(): void
	{
		foreach ($this->stores() as $name => $store) {
			$total = RemoteEngagementTotalsStore::MAX_ENTRIES + 2;
			for ($i = 0; $i < $total; $i++) {
				$store->put(new RemoteEngagementTotals(
					'https://peer.example/statuses/' . $i,
					likes: $i,
					boosts: null,
					fetchedAt: $this->now()->modify('+' . $i . ' seconds'),
				));
			}

			self::assertNull($store->find('https://peer.example/statuses/0'), $name);
			self::assertNull($store->find('https://peer.example/statuses/1'), $name);
			self::assertNotNull($store->find('https://peer.example/statuses/' . ($total - 1)), $name);
		}
	}

	public function testTheValueObjectRejectsOutOfRangeCounts(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new RemoteEngagementTotals(
			objectId: self::OBJECT,
			likes: RemoteEngagementTotals::MAX_COUNT + 1,
			boosts: null,
			fetchedAt: $this->now(),
		);
	}

	public function testTheValueObjectRejectsABlankObjectId(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new RemoteEngagementTotals('  ', 1, null, $this->now());
	}

	public function testStalenessIsMeasuredAgainstTheStoreTtl(): void
	{
		$fresh = new RemoteEngagementTotals(
			objectId: self::OBJECT,
			likes: 1,
			boosts: 1,
			fetchedAt: $this->now(),
		);
		$stale = new RemoteEngagementTotals(
			objectId: self::OBJECT,
			likes: 1,
			boosts: 1,
			fetchedAt: $this->now()->modify('-' . (RemoteEngagementTotalsStore::TTL_SECONDS + 1) . ' seconds'),
		);

		self::assertFalse($fresh->isStale($this->now()));
		self::assertTrue($stale->isStale($this->now()));
	}

	/**
	 * @return array<string, RemoteEngagementTotalsStore>
	 */
	private function stores(): array
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		RemoteEngagementTotalsSchema::create($connection);

		return [
			'in-memory' => new InMemoryRemoteEngagementTotalsStore(),
			'sql' => new PdoRemoteEngagementTotalsStore($connection),
		];
	}

	private function now(): DateTimeImmutable
	{
		return Time::parse(self::NOW);
	}
}
