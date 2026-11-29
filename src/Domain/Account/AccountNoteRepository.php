<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use DateTimeImmutable;

/**
 * Storage of private per-account notes.
 *
 * Every read and write is scoped to the owning account id: a note is never
 * visible to anybody but its owner, so the service layer always passes the
 * authenticated account. Saving a note for an existing `(owner, target)`
 * pair replaces the comment and refreshes `updated_at` while keeping
 * `created_at`; removing an absent note is a no-op.
 */
interface AccountNoteRepository
{
	public function save(AccountNote $note): void;

	public function find(string $userId, string $targetId): ?AccountNote;

	/**
	 * @return bool whether a stored note was removed
	 */
	public function remove(string $userId, string $targetId): bool;
}
