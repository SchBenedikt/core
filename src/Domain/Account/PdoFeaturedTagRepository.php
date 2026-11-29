<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDOException;

use function array_map;

/**
 * Featured hashtags in SQL.
 *
 * Every statement includes the account, so a guessed tag cannot read or
 * change another account's featured list. Reads are not owner-only because
 * the profile they decorate is public. The composite primary key is the
 * idempotency boundary; a duplicate insert is reported as a no-op only after
 * the row is confirmed to exist.
 */
final class PdoFeaturedTagRepository implements FeaturedTagRepository
{
	private const COLUMNS = 'user_id, hashtag, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function feature(string $accountId, string $tag, DateTimeImmutable $featuredAt): bool
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . FeaturedTagSchema::TABLE
				. ' (' . self::COLUMNS . ') VALUES (:user_id, :hashtag, :created_at)',
				[
					'user_id' => $accountId,
					'hashtag' => $tag,
					'created_at' => Time::format($featuredAt),
				],
			);

			return true;
		} catch (PDOException $exception) {
			if ($this->find($accountId, $tag) !== null) {
				return false;
			}

			throw new DatabaseException('The featured tag could not be stored.', 0, $exception);
		}
	}

	public function unfeature(string $accountId, string $tag): bool
	{
		return $this->db->execute(
			'DELETE FROM ' . FeaturedTagSchema::TABLE
			. ' WHERE user_id = :user_id AND hashtag = :hashtag',
			['user_id' => $accountId, 'hashtag' => $tag],
		) > 0;
	}

	public function find(string $accountId, string $tag): ?FeaturedTag
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . FeaturedTagSchema::TABLE
			. ' WHERE user_id = :user_id AND hashtag = :hashtag',
			['user_id' => $accountId, 'hashtag' => $tag],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function count(string $accountId): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . FeaturedTagSchema::TABLE . ' WHERE user_id = :user_id',
			['user_id' => $accountId],
		);
	}

	public function list(string $accountId): array
	{
		return array_map(
			fn (array $row): FeaturedTag => $this->hydrate($row),
			$this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . FeaturedTagSchema::TABLE
				. ' WHERE user_id = :user_id ORDER BY created_at ASC, hashtag ASC',
				['user_id' => $accountId],
			),
		);
	}

	public function tags(string $accountId): array
	{
		return array_map(
			static fn (FeaturedTag $featured): string => $featured->tag,
			$this->list($accountId),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): FeaturedTag
	{
		return new FeaturedTag(
			accountId: (string) $row['user_id'],
			tag: (string) $row['hashtag'],
			featuredAt: Time::parse((string) $row['created_at']),
		);
	}
}
