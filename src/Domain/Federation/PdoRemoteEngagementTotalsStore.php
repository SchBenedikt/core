<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;

use function array_filter;
use function array_unique;
use function array_values;
use function implode;
use function is_int;
use function is_string;
use function max;
use function trim;

/**
 * Totals storage in SQL.
 *
 * Expiry is enforced on every write, like the other bounded stores: a put
 * deletes rows older than the TTL before inserting, and trims the table back
 * under the cap oldest-first, so the cache stays bounded without a cron.
 */
final class PdoRemoteEngagementTotalsStore implements RemoteEngagementTotalsStore
{
	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function find(string $objectId): ?RemoteEngagementTotals
	{
		$objectId = trim($objectId);
		if ($objectId === '') {
			return null;
		}

		$row = $this->db->fetchOne(
			'SELECT object_id, likes, boosts, fetched_at FROM ' . RemoteEngagementTotalsSchema::TABLE
			. ' WHERE object_id = :object_id',
			['object_id' => $objectId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function findMany(array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_filter(
			$objectIds,
			static fn (mixed $objectId): bool => is_string($objectId) && trim($objectId) !== '',
		)));
		if ($objectIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($objectIds as $index => $objectId) {
			$name = 'object_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = trim($objectId);
		}

		$rows = $this->db->fetchAll(
			'SELECT object_id, likes, boosts, fetched_at FROM ' . RemoteEngagementTotalsSchema::TABLE
			. ' WHERE object_id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);

		$result = [];
		foreach ($rows as $row) {
			$totals = $this->hydrate($row);
			$result[$totals->objectId] = $totals;
		}

		return $result;
	}

	public function put(RemoteEngagementTotals $totals): void
	{
		$cutoff = $totals->fetchedAt->modify('-' . RemoteEngagementTotalsStore::TTL_SECONDS . ' seconds');

		$this->db->transaction(function (Connection $db) use ($totals, $cutoff): void {
			$db->execute(
				'DELETE FROM ' . RemoteEngagementTotalsSchema::TABLE . ' WHERE fetched_at < :cutoff',
				['cutoff' => Time::format($cutoff)],
			);

			$db->execute(
				'DELETE FROM ' . RemoteEngagementTotalsSchema::TABLE . ' WHERE object_id = :object_id',
				['object_id' => $totals->objectId],
			);

			$db->execute(
				'INSERT INTO ' . RemoteEngagementTotalsSchema::TABLE
				. ' (object_id, likes, boosts, fetched_at)'
				. ' VALUES (:object_id, :likes, :boosts, :fetched_at)',
				[
					'object_id' => $totals->objectId,
					'likes' => $totals->likes,
					'boosts' => $totals->boosts,
					'fetched_at' => Time::format($totals->fetchedAt),
				],
			);

			$total = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . RemoteEngagementTotalsSchema::TABLE);
			$excess = $total - RemoteEngagementTotalsStore::MAX_ENTRIES;
			if ($excess > 0) {
				$db->execute(
					'DELETE FROM ' . RemoteEngagementTotalsSchema::TABLE
					. ' WHERE object_id IN ('
					. 'SELECT object_id FROM ' . RemoteEngagementTotalsSchema::TABLE
					. ' ORDER BY fetched_at ASC, object_id ASC LIMIT ' . max(0, $excess)
					. ')',
				);
			}
		});
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): RemoteEngagementTotals
	{
		$likes = $row['likes'] ?? null;
		$boosts = $row['boosts'] ?? null;

		return new RemoteEngagementTotals(
			objectId: (string) $row['object_id'],
			likes: is_int($likes) ? $likes : (is_string($likes) && $likes !== '' ? (int) $likes : null),
			boosts: is_int($boosts) ? $boosts : (is_string($boosts) && $boosts !== '' ? (int) $boosts : null),
			fetchedAt: Time::parse((string) $row['fetched_at']),
		);
	}
}
