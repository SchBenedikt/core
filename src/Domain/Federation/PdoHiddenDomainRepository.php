<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

use function array_map;
use function array_values;

/**
 * Private per-user domain hides in SQL.
 *
 * The composite key is the upsert boundary, so hiding twice updates one row.
 * The same fixed-width timestamps as the rest of the core make the cursor
 * comparison portable across SQLite, MySQL and PostgreSQL.
 */
final class PdoHiddenDomainRepository implements HiddenDomainRepository
{
	private const COLUMNS = 'user_id, domain, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function save(HiddenDomain $hidden): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . HiddenDomainSchema::TABLE
				. ' (user_id, domain, created_at) VALUES (:user_id, :domain, :created_at)',
				[
					'user_id' => $hidden->userId,
					'domain' => $hidden->domain,
					'created_at' => Time::format($hidden->createdAt),
				],
			);

			return;
		} catch (Throwable $exception) {
			// The pair already exists: update the timestamp instead. A missing
			// table also lands here, so the update is the failure detector.
			try {
				$this->db->execute(
					'UPDATE ' . HiddenDomainSchema::TABLE
					. ' SET created_at = :created_at'
					. ' WHERE user_id = :user_id AND domain = :domain',
					[
						'created_at' => Time::format($hidden->createdAt),
						'user_id' => $hidden->userId,
						'domain' => $hidden->domain,
					],
				);
			} catch (Throwable $updateFailure) {
				throw new DatabaseException('The domain hide could not be stored.', 0, $updateFailure);
			}
		}
	}

	public function remove(string $userId, string $domain): bool
	{
		return $this->db->execute(
			'DELETE FROM ' . HiddenDomainSchema::TABLE
			. ' WHERE user_id = :user_id AND domain = :domain',
			['user_id' => $userId, 'domain' => $domain],
		) > 0;
	}

	public function find(string $userId, string $domain): ?HiddenDomain
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . HiddenDomainSchema::TABLE
			. ' WHERE user_id = :user_id AND domain = :domain',
			['user_id' => $userId, 'domain' => $domain],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function forUser(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeDomain = null,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . HiddenDomainSchema::TABLE
			. ' WHERE user_id = :user_id';
		$parameters = ['user_id' => $userId];

		if ($before !== null) {
			if ($beforeDomain === null) {
				$sql .= ' AND created_at < :before';
			} else {
				$sql .= ' AND (created_at < :before OR (created_at = :before AND domain < :before_domain))';
				$parameters['before_domain'] = $beforeDomain;
			}
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY created_at DESC, domain DESC LIMIT ' . max(1, $limit);

		$rows = $this->db->fetchAll($sql, $parameters);

		return array_values(array_map($this->hydrate(...), $rows));
	}

	public function domainsFor(string $userId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT domain FROM ' . HiddenDomainSchema::TABLE . ' WHERE user_id = :user_id',
			['user_id' => $userId],
		);

		return array_values(array_map(
			static fn (array $row): string => (string) $row['domain'],
			$rows,
		));
	}

	public function userIdsForDomain(string $domain): array
	{
		$rows = $this->db->fetchAll(
			'SELECT user_id FROM ' . HiddenDomainSchema::TABLE . ' WHERE domain = :domain ORDER BY user_id',
			['domain' => $domain],
		);

		return array_values(array_map(
			static fn (array $row): string => (string) $row['user_id'],
			$rows,
		));
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): HiddenDomain
	{
		return new HiddenDomain(
			(string) $row['user_id'],
			(string) $row['domain'],
			Time::parse((string) $row['created_at']),
		);
	}
}
