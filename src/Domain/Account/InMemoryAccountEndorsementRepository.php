<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use function array_filter;
use function array_slice;
use function array_values;
use function strcmp;
use function usort;

/**
 * Account endorsements in memory.
 *
 * The key mirrors the SQL unique index so the two repositories share the
 * same idempotency and ordering semantics.
 */
final class InMemoryAccountEndorsementRepository implements AccountEndorsementRepository
{
	/**
	 * @var array<string, AccountEndorsement>
	 */
	private array $endorsements = [];

	public function endorse(AccountEndorsement $endorsement): bool
	{
		$key = $this->key($endorsement->userId, $endorsement->targetId);
		if (isset($this->endorsements[$key])) {
			return false;
		}

		$this->endorsements[$key] = $endorsement;

		return true;
	}

	public function unendorse(string $userId, string $targetId): bool
	{
		$key = $this->key($userId, $targetId);
		if (!isset($this->endorsements[$key])) {
			return false;
		}

		unset($this->endorsements[$key]);

		return true;
	}

	public function find(string $userId, string $targetId): ?AccountEndorsement
	{
		return $this->endorsements[$this->key($userId, $targetId)] ?? null;
	}

	public function isEndorsed(string $userId, string $targetId): bool
	{
		return isset($this->endorsements[$this->key($userId, $targetId)]);
	}

	public function list(string $userId, int $limit, int $offset): array
	{
		$endorsements = array_values(array_filter(
			$this->endorsements,
			static fn (AccountEndorsement $endorsement): bool => $endorsement->userId === $userId,
		));

		usort(
			$endorsements,
			static fn (AccountEndorsement $left, AccountEndorsement $right): int => ($right->endorsedAt <=> $left->endorsedAt)
				?: strcmp($right->id, $left->id),
		);

		return array_slice($endorsements, $offset, $limit);
	}

	private function key(string $userId, string $targetId): string
	{
		return $userId . "\0" . $targetId;
	}
}
