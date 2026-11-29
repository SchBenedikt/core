<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use DateTimeImmutable;

/**
 * Storage of public per-account featured hashtags.
 *
 * Reads are scoped to one account but are not owner-only: the profile a
 * featured tag is drawn on is public, so any reader may list an account's
 * tags. Writes are owner-scoped by the service layer, which passes the
 * authenticated account id. Featuring an already featured tag is a
 * successful no-op that keeps the original timestamp; unfeaturing an absent
 * tag is a no-op as well.
 */
interface FeaturedTagRepository
{
	/**
	 * @return bool whether a new row was inserted
	 */
	public function feature(string $accountId, string $tag, DateTimeImmutable $featuredAt): bool;

	/**
	 * @return bool whether a featured row was removed
	 */
	public function unfeature(string $accountId, string $tag): bool;

	public function find(string $accountId, string $tag): ?FeaturedTag;

	public function count(string $accountId): int;

	/**
	 * The account's featured tags in profile order: oldest first with the
	 * tag ascending on a tie. The list is unpaged — the service enforces
	 * {@see FeaturedTag::MAX_PER_ACCOUNT}.
	 *
	 * @return list<FeaturedTag>
	 */
	public function list(string $accountId): array;

	/**
	 * Every tag the account features, in profile order. The service uses
	 * this to exclude featured tags from suggestions; the follow limit keeps
	 * it bounded.
	 *
	 * @return list<string>
	 */
	public function tags(string $accountId): array;
}
