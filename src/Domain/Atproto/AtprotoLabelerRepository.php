<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * Persisted labeler subscriptions and per-viewer label preferences.
 *
 * Every method is scoped to one local user; `accountDid` additionally scopes
 * to one linked AT identity so multi-identity accounts stay isolated. A null
 * `accountDid` reads or clears rows under every linked identity.
 */
interface AtprotoLabelerRepository
{
	/**
	 * The user's labeler subscriptions, newest first.
	 *
	 * @return list<AtprotoLabelerSubscription>
	 */
	public function subscriptions(string $userId, ?string $accountDid = null): array;

	public function findSubscription(
		string $userId,
		string $accountDid,
		string $labelerDid,
	): ?AtprotoLabelerSubscription;

	public function saveSubscription(AtprotoLabelerSubscription $subscription): void;

	/**
	 * Removes the subscription. A null `accountDid` removes the labeler under
	 * every linked identity of the user.
	 */
	public function deleteSubscription(string $userId, ?string $accountDid, string $labelerDid): void;

	/**
	 * The user's label preferences, wildcard last then newest first.
	 *
	 * @return list<AtprotoLabelPreference>
	 */
	public function preferences(string $userId, ?string $accountDid = null): array;

	public function findPreference(
		string $userId,
		string $accountDid,
		string $labelValue,
	): ?AtprotoLabelPreference;

	public function savePreference(AtprotoLabelPreference $preference): void;

	/**
	 * Removes the preference. A null `accountDid` removes the value under
	 * every linked identity of the user.
	 */
	public function deletePreference(string $userId, ?string $accountDid, string $labelValue): void;
}
