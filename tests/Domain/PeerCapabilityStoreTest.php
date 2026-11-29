<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\InMemoryPeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\PeerCapability;
use AlohaSocial\Core\Domain\Federation\PeerCapabilitySchema;
use AlohaSocial\Core\Domain\Federation\PeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\PdoPeerCapabilityStore;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The bounded cache of peer NodeInfo answers.
 *
 * Both adapters must answer the same: a host lookup in normalized form, a
 * replace on put, expiry and the row cap enforced on write. The contract is
 * asserted against both so they stay interchangeable.
 */
final class PeerCapabilityStoreTest extends TestCase
{
	private const NOW = '2026-11-11T10:00:00Z';

	public function testAStoredCapabilityIsFoundByItsNormalizedHost(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new PeerCapability(
				host: 'Video.Example.COM',
				software: 'PeerTube',
				checkedAt: $this->now(),
			));

			$found = $store->find('video.example.com');

			self::assertNotNull($found, $name);
			self::assertSame('video.example.com', $found->host, $name);
			self::assertSame('peertube', $found->software, $name);
			self::assertSame(Time::format($this->now()), Time::format($found->checkedAt), $name);
		}
	}

	public function testAnUnknownHostIsNull(): void
	{
		foreach ($this->stores() as $name => $store) {
			self::assertNull($store->find('nobody.example'), $name);
		}
	}

	public function testASoftwarelessAnswerIsStillAKnownAnswer(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new PeerCapability(
				host: 'silent.example',
				software: null,
				checkedAt: $this->now(),
			));

			$found = $store->find('silent.example');

			self::assertNotNull($found, $name);
			self::assertNull($found->software, $name);
		}
	}

	public function testAPutReplacesTheEarlierAnswer(): void
	{
		foreach ($this->stores() as $name => $store) {
			$store->put(new PeerCapability('peer.example', 'pixelfed', $this->now()));
			$store->put(new PeerCapability(
				'peer.example',
				'peertube',
				$this->now()->modify('+1 hour'),
			));

			$found = $store->find('peer.example');

			self::assertNotNull($found, $name);
			self::assertSame('peertube', $found->software, $name);
			self::assertSame(
				Time::format($this->now()->modify('+1 hour')),
				Time::format($found->checkedAt),
				$name,
			);
		}
	}

	public function testAnExpiredEntryIsPrunedOnWrite(): void
	{
		foreach ($this->stores() as $name => $store) {
			$old = $this->now()->modify('-' . (PeerCapabilityStore::TTL_SECONDS + 60) . ' seconds');
			$store->put(new PeerCapability('stale.example', 'peertube', $old));
			$store->put(new PeerCapability('fresh.example', 'pixelfed', $this->now()));

			self::assertNull($store->find('stale.example'), $name);
			self::assertNotNull($store->find('fresh.example'), $name);
		}
	}

	public function testTheStoreEvictsTheOldestEntriesBeyondItsCap(): void
	{
		foreach ($this->stores() as $name => $store) {
			$total = PeerCapabilityStore::MAX_ENTRIES + 2;
			for ($i = 0; $i < $total; $i++) {
				$store->put(new PeerCapability(
					'peer' . $i . '.example',
					'peertube',
					$this->now()->modify('+' . $i . ' seconds'),
				));
			}

			self::assertNull($store->find('peer0.example'), $name);
			self::assertNull($store->find('peer1.example'), $name);
			self::assertNotNull($store->find('peer' . ($total - 1) . '.example'), $name);
		}
	}

	/**
	 * @return array<string, PeerCapabilityStore>
	 */
	private function stores(): array
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		PeerCapabilitySchema::create($connection);

		return [
			'in-memory' => new InMemoryPeerCapabilityStore(),
			'sql' => new PdoPeerCapabilityStore($connection),
		];
	}

	private function now(): \DateTimeImmutable
	{
		return Time::parse(self::NOW);
	}
}
