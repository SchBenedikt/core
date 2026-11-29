<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use DateTimeImmutable;

/**
 * Account notes in memory.
 *
 * The key mirrors the SQL primary key so the two repositories share the same
 * upsert semantics.
 */
final class InMemoryAccountNoteRepository implements AccountNoteRepository
{
	/**
	 * @var array<string, AccountNote>
	 */
	private array $notes = [];

	public function save(AccountNote $note): void
	{
		$key = $this->key($note->userId, $note->targetId);
		$existing = $this->notes[$key] ?? null;

		$this->notes[$key] = $existing === null
			? $note
			: new AccountNote(
				userId: $note->userId,
				targetId: $note->targetId,
				comment: $note->comment,
				createdAt: $existing->createdAt,
				updatedAt: $note->updatedAt,
			);
	}

	public function find(string $userId, string $targetId): ?AccountNote
	{
		return $this->notes[$this->key($userId, $targetId)] ?? null;
	}

	public function remove(string $userId, string $targetId): bool
	{
		$key = $this->key($userId, $targetId);
		if (!isset($this->notes[$key])) {
			return false;
		}

		unset($this->notes[$key]);

		return true;
	}

	private function key(string $userId, string $targetId): string
	{
		return $userId . "\0" . $targetId;
	}
}
