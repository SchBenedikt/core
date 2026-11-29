<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

/**
 * Storage of private per-user domain hides.
 *
 * `save` is an upsert keyed by (user, domain), which makes hiding twice
 * idempotent without a second row. Every read is scoped to the owner.
 */
interface HiddenDomainRepository
{
	public function save(HiddenDomain $hidden): void;

	/**
	 * Deletes only the owner's hide. Deleting an absent pair is a no-op.
	 *
	 * @return bool whether a row was removed
	 */
	public function remove(string $userId, string $domain): bool;

	/**
	 * The stored row for the owner, or null.
	 */
	public function find(string $userId, string $domain): ?HiddenDomain;

	/**
	 * Newest hides first, with the domain as the tie-break.
	 *
	 * @return list<HiddenDomain>
	 */
	public function forUser(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeDomain = null,
	): array;

	/**
	 * The owner's hidden domains as a flat list, for eligibility checks.
	 *
	 * @return list<string>
	 */
	public function domainsFor(string $userId): array;

	/**
	 * Local accounts that hide the given normalized domain.
	 *
	 * Used where one event fans out to many recipients and each recipient's
	 * hide set must be honoured without a per-recipient lookup.
	 *
	 * @return list<string>
	 */
	public function userIdsForDomain(string $domain): array;
}
