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

use function array_map;

/**
 * SQL adapter for labeler subscriptions and label preferences.
 *
 * Reads are owner-scoped by `user_id`; the optional `account_did` filter
 * keeps each linked AT identity's trust settings separate. Saving is a
 * find-then-write upsert so no vendor-specific ON CONFLICT syntax is needed.
 */
final class PdoAtprotoLabelerRepository implements AtprotoLabelerRepository
{
	private const SUBSCRIPTION_COLUMNS = 'user_id, account_did, labeler_did, created_at';

	private const PREFERENCE_COLUMNS = 'user_id, account_did, label_value, action, updated_at';

	public function __construct(private readonly Connection $db)
	{
	}

	public function subscriptions(string $userId, ?string $accountDid = null): array
	{
		$sql = 'SELECT ' . self::SUBSCRIPTION_COLUMNS . ' FROM ' . AtprotoLabelerSchema::SUBSCRIPTION_TABLE
			. ' WHERE user_id = :user';
		$parameters = ['user' => $userId];

		if ($accountDid !== null) {
			$sql .= ' AND account_did = :account_did';
			$parameters['account_did'] = $accountDid;
		}

		$sql .= ' ORDER BY created_at DESC, labeler_did ASC';

		try {
			$rows = $this->db->fetchAll($sql, $parameters);
		} catch (PDOException $exception) {
			throw new DatabaseException('Labeler subscriptions could not be read.', 0, $exception);
		}

		return array_map(
			static fn (array $row): AtprotoLabelerSubscription => new AtprotoLabelerSubscription(
				(string) $row['user_id'],
				(string) $row['account_did'],
				(string) $row['labeler_did'],
				Time::parse((string) $row['created_at']),
			),
			$rows,
		);
	}

	public function findSubscription(
		string $userId,
		string $accountDid,
		string $labelerDid,
	): ?AtprotoLabelerSubscription {
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::SUBSCRIPTION_COLUMNS . ' FROM ' . AtprotoLabelerSchema::SUBSCRIPTION_TABLE
				. ' WHERE user_id = :user AND account_did = :account_did AND labeler_did = :labeler_did',
				['user' => $userId, 'account_did' => $accountDid, 'labeler_did' => $labelerDid],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Labeler subscription could not be read.', 0, $exception);
		}

		return $row === null ? null : new AtprotoLabelerSubscription(
			(string) $row['user_id'],
			(string) $row['account_did'],
			(string) $row['labeler_did'],
			Time::parse((string) $row['created_at']),
		);
	}

	public function saveSubscription(AtprotoLabelerSubscription $subscription): void
	{
		$parameters = [
			'user_id' => $subscription->userId,
			'account_did' => $subscription->accountDid,
			'labeler_did' => $subscription->labelerDid,
			'created_at' => Time::format($subscription->createdAt),
		];

		// Find-then-write keeps the upsert portable across drivers.
		if ($this->findSubscription($subscription->userId, $subscription->accountDid, $subscription->labelerDid) !== null) {
			try {
				$this->db->execute(
					'UPDATE ' . AtprotoLabelerSchema::SUBSCRIPTION_TABLE . ' SET created_at = :created_at'
					. ' WHERE user_id = :user_id AND account_did = :account_did AND labeler_did = :labeler_did',
					$parameters,
				);
			} catch (PDOException $exception) {
				throw new DatabaseException('Labeler subscription could not be saved.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . AtprotoLabelerSchema::SUBSCRIPTION_TABLE . ' (' . self::SUBSCRIPTION_COLUMNS . ')'
				. ' VALUES (:user_id, :account_did, :labeler_did, :created_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('Labeler subscription could not be stored.', 0, $exception);
		}
	}

	public function deleteSubscription(string $userId, ?string $accountDid, string $labelerDid): void
	{
		$sql = 'DELETE FROM ' . AtprotoLabelerSchema::SUBSCRIPTION_TABLE
			. ' WHERE user_id = :user AND labeler_did = :labeler_did';
		$parameters = ['user' => $userId, 'labeler_did' => $labelerDid];

		if ($accountDid !== null) {
			$sql .= ' AND account_did = :account_did';
			$parameters['account_did'] = $accountDid;
		}

		try {
			$this->db->execute($sql, $parameters);
		} catch (PDOException $exception) {
			throw new DatabaseException('Labeler subscription could not be deleted.', 0, $exception);
		}
	}

	public function preferences(string $userId, ?string $accountDid = null): array
	{
		$sql = 'SELECT ' . self::PREFERENCE_COLUMNS . ' FROM ' . AtprotoLabelerSchema::PREFERENCE_TABLE
			. ' WHERE user_id = :user';
		$parameters = ['user' => $userId];

		if ($accountDid !== null) {
			$sql .= ' AND account_did = :account_did';
			$parameters['account_did'] = $accountDid;
		}

		$sql .= " ORDER BY CASE WHEN label_value = '*' THEN 1 ELSE 0 END, updated_at DESC, label_value ASC";

		try {
			$rows = $this->db->fetchAll($sql, $parameters);
		} catch (PDOException $exception) {
			throw new DatabaseException('Label preferences could not be read.', 0, $exception);
		}

		return array_map(
			static fn (array $row): AtprotoLabelPreference => new AtprotoLabelPreference(
				(string) $row['user_id'],
				(string) $row['account_did'],
				(string) $row['label_value'],
				AtprotoLabelAction::from((string) $row['action']),
				Time::parse((string) $row['updated_at']),
			),
			$rows,
		);
	}

	public function findPreference(
		string $userId,
		string $accountDid,
		string $labelValue,
	): ?AtprotoLabelPreference {
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::PREFERENCE_COLUMNS . ' FROM ' . AtprotoLabelerSchema::PREFERENCE_TABLE
				. ' WHERE user_id = :user AND account_did = :account_did AND label_value = :label_value',
				['user' => $userId, 'account_did' => $accountDid, 'label_value' => $labelValue],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Label preference could not be read.', 0, $exception);
		}

		return $row === null ? null : new AtprotoLabelPreference(
			(string) $row['user_id'],
			(string) $row['account_did'],
			(string) $row['label_value'],
			AtprotoLabelAction::from((string) $row['action']),
			Time::parse((string) $row['updated_at']),
		);
	}

	public function savePreference(AtprotoLabelPreference $preference): void
	{
		$parameters = [
			'user_id' => $preference->userId,
			'account_did' => $preference->accountDid,
			'label_value' => $preference->labelValue,
			'action' => $preference->action->value,
			'updated_at' => Time::format($preference->updatedAt),
		];

		if ($this->findPreference($preference->userId, $preference->accountDid, $preference->labelValue) !== null) {
			try {
				$this->db->execute(
					'UPDATE ' . AtprotoLabelerSchema::PREFERENCE_TABLE . ' SET action = :action, updated_at = :updated_at'
					. ' WHERE user_id = :user_id AND account_did = :account_did AND label_value = :label_value',
					$parameters,
				);
			} catch (PDOException $exception) {
				throw new DatabaseException('Label preference could not be saved.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . AtprotoLabelerSchema::PREFERENCE_TABLE . ' (' . self::PREFERENCE_COLUMNS . ')'
				. ' VALUES (:user_id, :account_did, :label_value, :action, :updated_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('Label preference could not be stored.', 0, $exception);
		}
	}

	public function deletePreference(string $userId, ?string $accountDid, string $labelValue): void
	{
		$sql = 'DELETE FROM ' . AtprotoLabelerSchema::PREFERENCE_TABLE
			. ' WHERE user_id = :user AND label_value = :label_value';
		$parameters = ['user' => $userId, 'label_value' => $labelValue];

		if ($accountDid !== null) {
			$sql .= ' AND account_did = :account_did';
			$parameters['account_did'] = $accountDid;
		}

		try {
			$this->db->execute($sql, $parameters);
		} catch (PDOException $exception) {
			throw new DatabaseException('Label preference could not be deleted.', 0, $exception);
		}
	}
}
