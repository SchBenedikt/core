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
use function is_string;
use function uasort;

/**
 * The engagement-totals cache in memory, for tests, the demo and the
 * reference assembly.
 *
 * The same expiry and row cap as the SQL adapter; the shared contract test
 * is what keeps the two interchangeable.
 */
final class InMemoryRemoteEngagementTotalsStore implements RemoteEngagementTotalsStore
{
	/**
	 * @var array<string, RemoteEngagementTotals>
	 */
	private array $totals = [];

	public function find(string $objectId): ?RemoteEngagementTotals
	{
		$objectId = trim($objectId);

		return $objectId === '' ? null : ($this->totals[$objectId] ?? null);
	}

	public function findMany(array $objectIds): array
	{
		$result = [];
		foreach ($objectIds as $objectId) {
			if (!is_string($objectId)) {
				continue;
			}

			$totals = $this->find($objectId);
			if ($totals !== null) {
				$result[$totals->objectId] = $totals;
			}
		}

		return $result;
	}

	public function put(RemoteEngagementTotals $totals): void
	{
		$this->totals[$totals->objectId] = $totals;
		$this->prune($totals->fetchedAt);
	}

	private function prune(DateTimeImmutable $now): void
	{
		$cutoff = $now->getTimestamp() - RemoteEngagementTotalsStore::TTL_SECONDS;
		foreach ($this->totals as $objectId => $entry) {
			if ($entry->fetchedAt->getTimestamp() < $cutoff) {
				unset($this->totals[$objectId]);
			}
		}

		if (count($this->totals) <= RemoteEngagementTotalsStore::MAX_ENTRIES) {
			return;
		}

		uasort(
			$this->totals,
			static fn (RemoteEngagementTotals $a, RemoteEngagementTotals $b): int => $a->fetchedAt <=> $b->fetchedAt,
		);

		$excess = count($this->totals) - RemoteEngagementTotalsStore::MAX_ENTRIES;
		foreach (array_keys($this->totals) as $objectId) {
			if ($excess <= 0) {
				break;
			}

			unset($this->totals[$objectId]);
			$excess--;
		}
	}
}
