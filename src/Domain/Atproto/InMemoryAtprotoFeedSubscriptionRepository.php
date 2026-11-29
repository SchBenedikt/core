<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * In-memory subscriptions for tests, the demo and tools.
 */
final class InMemoryAtprotoFeedSubscriptionRepository implements AtprotoFeedSubscriptionRepository
{
	/**
	 * @var array<string, AtprotoFeedSubscription> keyed by user, account DID and feed URI
	 */
	private array $subscriptions = [];

	public function subscriptions(string $userId, ?string $accountDid = null): array
	{
		$matches = [];
		foreach ($this->subscriptions as $subscription) {
			if ($subscription->userId !== $userId) {
				continue;
			}

			if ($accountDid !== null && $subscription->accountDid !== $accountDid) {
				continue;
			}

			$matches[] = $subscription;
		}

		usort($matches, static function (AtprotoFeedSubscription $a, AtprotoFeedSubscription $b): int {
			if ($a->pinned !== $b->pinned) {
				return $a->pinned ? -1 : 1;
			}

			return $b->createdAt <=> $a->createdAt;
		});

		return $matches;
	}

	public function find(string $userId, string $accountDid, string $feedUri): ?AtprotoFeedSubscription
	{
		return $this->subscriptions[$this->key($userId, $accountDid, $feedUri)] ?? null;
	}

	public function save(AtprotoFeedSubscription $subscription): void
	{
		$this->subscriptions[$this->key(
			$subscription->userId,
			$subscription->accountDid,
			$subscription->feedUri,
		)] = $subscription;
	}

	public function delete(string $userId, ?string $accountDid, string $feedUri): void
	{
		foreach ($this->subscriptions as $key => $subscription) {
			if ($subscription->userId !== $userId || $subscription->feedUri !== $feedUri) {
				continue;
			}

			if ($accountDid !== null && $subscription->accountDid !== $accountDid) {
				continue;
			}

			unset($this->subscriptions[$key]);
		}
	}

	private function key(string $userId, string $accountDid, string $feedUri): string
	{
		return $userId . '|' . $accountDid . '|' . $feedUri;
	}
}
