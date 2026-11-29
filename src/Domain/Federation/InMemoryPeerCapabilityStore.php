<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

use function array_keys;
use function count;
use function uasort;

/**
 * The capability cache in memory, for tests, the demo and the reference
 * assembly.
 *
 * The same expiry and row cap as the SQL adapter; the shared contract test
 * is what keeps the two interchangeable.
 */
final class InMemoryPeerCapabilityStore implements PeerCapabilityStore
{
	/**
	 * @var array<string, PeerCapability>
	 */
	private array $capabilities = [];

	public function find(string $host): ?PeerCapability
	{
		return $this->capabilities[PeerCapability::normalizeHost($host)] ?? null;
	}

	public function put(PeerCapability $capability): void
	{
		$this->capabilities[$capability->host] = $capability;
		$this->prune($capability->checkedAt);
	}

	private function prune(DateTimeImmutable $now): void
	{
		$cutoff = $now->getTimestamp() - PeerCapabilityStore::TTL_SECONDS;
		foreach ($this->capabilities as $host => $capability) {
			if ($capability->checkedAt->getTimestamp() < $cutoff) {
				unset($this->capabilities[$host]);
			}
		}

		if (count($this->capabilities) <= PeerCapabilityStore::MAX_ENTRIES) {
			return;
		}

		uasort(
			$this->capabilities,
			static fn (PeerCapability $a, PeerCapability $b): int => $a->checkedAt <=> $b->checkedAt,
		);

		$excess = count($this->capabilities) - PeerCapabilityStore::MAX_ENTRIES;
		foreach (array_keys($this->capabilities) as $host) {
			if ($excess <= 0) {
				break;
			}

			unset($this->capabilities[$host]);
			$excess--;
		}
	}
}
