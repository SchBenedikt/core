<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;

use function is_string;
use function max;

/**
 * Capability storage in SQL.
 *
 * Expiry is enforced on every write, like the other bounded stores: a put
 * deletes rows older than the TTL before inserting, and trims the table back
 * under the cap oldest-first, so the cache stays bounded without a cron.
 */
final class PdoPeerCapabilityStore implements PeerCapabilityStore
{
	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function find(string $host): ?PeerCapability
	{
		$row = $this->db->fetchOne(
			'SELECT host, software, checked_at FROM ' . PeerCapabilitySchema::TABLE
			. ' WHERE host = :host',
			['host' => PeerCapability::normalizeHost($host)],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function put(PeerCapability $capability): void
	{
		$cutoff = $capability->checkedAt->modify('-' . PeerCapabilityStore::TTL_SECONDS . ' seconds');

		$this->db->transaction(function (Connection $db) use ($capability, $cutoff): void {
			$db->execute(
				'DELETE FROM ' . PeerCapabilitySchema::TABLE . ' WHERE checked_at < :cutoff',
				['cutoff' => Time::format($cutoff)],
			);

			$db->execute(
				'DELETE FROM ' . PeerCapabilitySchema::TABLE . ' WHERE host = :host',
				['host' => $capability->host],
			);

			$db->execute(
				'INSERT INTO ' . PeerCapabilitySchema::TABLE . ' (host, software, checked_at)'
				. ' VALUES (:host, :software, :checked_at)',
				[
					'host' => $capability->host,
					'software' => $capability->software,
					'checked_at' => Time::format($capability->checkedAt),
				],
			);

			$total = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . PeerCapabilitySchema::TABLE);
			$excess = $total - PeerCapabilityStore::MAX_ENTRIES;
			if ($excess > 0) {
				$db->execute(
					'DELETE FROM ' . PeerCapabilitySchema::TABLE
					. ' WHERE host IN ('
					. 'SELECT host FROM ' . PeerCapabilitySchema::TABLE
					. ' ORDER BY checked_at ASC, host ASC LIMIT ' . max(0, $excess)
					. ')',
				);
			}
		});
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): PeerCapability
	{
		$software = $row['software'] ?? null;

		return new PeerCapability(
			host: (string) $row['host'],
			software: is_string($software) && $software !== '' ? $software : null,
			checkedAt: Time::parse((string) $row['checked_at']),
		);
	}
}
