<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * Persisted saved-feed subscriptions.
 *
 * Every method is scoped to one local user; a subscription additionally
 * records which linked AT identity saved it, so `accountDid` filters keep
 * identities isolated on a multi-identity account.
 */
interface AtprotoFeedSubscriptionRepository
{
	/**
	 * The user's subscriptions, pinned first and then newest first.
	 *
	 * @return list<AtprotoFeedSubscription>
	 */
	public function subscriptions(string $userId, ?string $accountDid = null): array;

	public function find(string $userId, string $accountDid, string $feedUri): ?AtprotoFeedSubscription;

	public function save(AtprotoFeedSubscription $subscription): void;

	/**
	 * Removes the subscription. A null `accountDid` removes the feed under
	 * every linked identity of the user.
	 */
	public function delete(string $userId, ?string $accountDid, string $feedUri): void;
}
