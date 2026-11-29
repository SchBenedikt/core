<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

/**
 * Storage of public per-account endorsements.
 *
 * Reads are scoped to one account but are not owner-only beyond the
 * viewer's own list: an endorsement is public profile metadata. Writes are
 * owner-scoped by the service layer, which passes the authenticated account
 * id. Featuring an already featured account is a successful no-op that
 * keeps the original id and timestamp; unfeaturing an absent account is a
 * no-op as well.
 */
interface AccountEndorsementRepository
{
	/**
	 * @return bool whether a new row was inserted
	 */
	public function endorse(AccountEndorsement $endorsement): bool;

	/**
	 * @return bool whether an endorsement row was removed
	 */
	public function unendorse(string $userId, string $targetId): bool;

	public function find(string $userId, string $targetId): ?AccountEndorsement;

	/**
	 * Whether the owner currently endorses the target.
	 */
	public function isEndorsed(string $userId, string $targetId): bool;

	/**
	 * The owner's endorsements newest first. The service bounds the page.
	 *
	 * @return list<AccountEndorsement>
	 */
	public function list(string $userId, int $limit, int $offset): array;
}
