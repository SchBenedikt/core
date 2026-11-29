<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PDOException;
use Throwable;

/**
 * SQL adapter for saved feed subscriptions.
 *
 * Reads are owner-scoped by `user_id`; the optional `account_did` filter
 * keeps each linked AT identity's subscriptions separate. Saving is a
 * find-then-write upsert so no vendor-specific ON CONFLICT syntax is needed.
 */
final class PdoAtprotoFeedSubscriptionRepository implements AtprotoFeedSubscriptionRepository
{
	private const COLUMNS = 'user_id, account_did, feed_uri, cid, name, description,'
		. ' avatar, creator_handle, creator_did, pinned, created_at';

	public function __construct(private readonly Connection $db)
	{
	}

	public function subscriptions(string $userId, ?string $accountDid = null): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . AtprotoFeedSubscriptionSchema::TABLE
			. ' WHERE user_id = :user';
		$parameters = ['user' => $userId];

		if ($accountDid !== null) {
			$sql .= ' AND account_did = :account_did';
			$parameters['account_did'] = $accountDid;
		}

		$sql .= ' ORDER BY pinned DESC, created_at DESC, feed_uri ASC';

		try {
			$rows = $this->db->fetchAll($sql, $parameters);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed subscriptions could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): AtprotoFeedSubscription => $this->hydrate($row), $rows);
	}

	public function find(string $userId, string $accountDid, string $feedUri): ?AtprotoFeedSubscription
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . AtprotoFeedSubscriptionSchema::TABLE
				. ' WHERE user_id = :user AND account_did = :account_did AND feed_uri = :feed_uri',
				['user' => $userId, 'account_did' => $accountDid, 'feed_uri' => $feedUri],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed subscription could not be read.', 0, $exception);
		}

		return $row === null ? null : $this->hydrate($row);
	}

	public function save(AtprotoFeedSubscription $subscription): void
	{
		$parameters = [
			'user_id' => $subscription->userId,
			'account_did' => $subscription->accountDid,
			'feed_uri' => $subscription->feedUri,
			'cid' => $subscription->cid,
			'name' => $subscription->name,
			'description' => $subscription->description,
			'avatar' => $subscription->avatar,
			'creator_handle' => $subscription->creatorHandle,
			'creator_did' => $subscription->creatorDid,
			'pinned' => $subscription->pinned ? 1 : 0,
			'created_at' => Time::format($subscription->createdAt),
		];

		// Find-then-write keeps the upsert portable across drivers.
		if ($this->find($subscription->userId, $subscription->accountDid, $subscription->feedUri) !== null) {
			try {
				$this->db->execute(
					'UPDATE ' . AtprotoFeedSubscriptionSchema::TABLE . ' SET'
					. ' cid = :cid, name = :name, description = :description, avatar = :avatar,'
					. ' creator_handle = :creator_handle, creator_did = :creator_did,'
					. ' pinned = :pinned, created_at = :created_at'
					. ' WHERE user_id = :user_id AND account_did = :account_did'
					. ' AND feed_uri = :feed_uri',
					[
						'user_id' => $parameters['user_id'],
						'account_did' => $parameters['account_did'],
						'feed_uri' => $parameters['feed_uri'],
						'cid' => $parameters['cid'],
						'name' => $parameters['name'],
						'description' => $parameters['description'],
						'avatar' => $parameters['avatar'],
						'creator_handle' => $parameters['creator_handle'],
						'creator_did' => $parameters['creator_did'],
						'pinned' => $parameters['pinned'],
						'created_at' => $parameters['created_at'],
					],
				);
			} catch (PDOException $exception) {
				throw new DatabaseException('Feed subscription could not be saved.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . AtprotoFeedSubscriptionSchema::TABLE . ' (' . self::COLUMNS . ')'
				. ' VALUES (:user_id, :account_did, :feed_uri, :cid, :name, :description,'
				. ' :avatar, :creator_handle, :creator_did, :pinned, :created_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('Feed subscription could not be stored.', 0, $exception);
		}
	}

	public function delete(string $userId, ?string $accountDid, string $feedUri): void
	{
		$sql = 'DELETE FROM ' . AtprotoFeedSubscriptionSchema::TABLE
			. ' WHERE user_id = :user AND feed_uri = :feed_uri';
		$parameters = ['user' => $userId, 'feed_uri' => $feedUri];

		if ($accountDid !== null) {
			$sql .= ' AND account_did = :account_did';
			$parameters['account_did'] = $accountDid;
		}

		try {
			$this->db->execute($sql, $parameters);
		} catch (PDOException $exception) {
			throw new DatabaseException('Feed subscription could not be deleted.', 0, $exception);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): AtprotoFeedSubscription
	{
		return new AtprotoFeedSubscription(
			userId: (string) $row['user_id'],
			accountDid: (string) $row['account_did'],
			feedUri: (string) $row['feed_uri'],
			cid: (string) $row['cid'],
			name: self::nullableString($row['name'] ?? null),
			description: self::nullableString($row['description'] ?? null),
			avatar: self::nullableString($row['avatar'] ?? null),
			creatorHandle: self::nullableString($row['creator_handle'] ?? null),
			creatorDid: self::nullableString($row['creator_did'] ?? null),
			pinned: (int) ($row['pinned'] ?? 0) === 1,
			createdAt: Time::parse((string) $row['created_at']),
		);
	}

	private static function nullableString(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}

		$value = (string) $value;

		return $value === '' ? null : $value;
	}
}
