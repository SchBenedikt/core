<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use function usort;

/**
 * In-memory labeler trust store, mirroring the SQL primary keys.
 */
final class InMemoryAtprotoLabelerRepository implements AtprotoLabelerRepository
{
	/** @var array<string, AtprotoLabelerSubscription> */
	private array $subscriptions = [];

	/** @var array<string, AtprotoLabelPreference> */
	private array $preferences = [];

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

		usort($matches, static fn (AtprotoLabelerSubscription $a, AtprotoLabelerSubscription $b): int
			=> $b->createdAt <=> $a->createdAt);

		return $matches;
	}

	public function findSubscription(
		string $userId,
		string $accountDid,
		string $labelerDid,
	): ?AtprotoLabelerSubscription {
		return $this->subscriptions[$this->subscriptionKey($userId, $accountDid, $labelerDid)] ?? null;
	}

	public function saveSubscription(AtprotoLabelerSubscription $subscription): void
	{
		$this->subscriptions[$this->subscriptionKey(
			$subscription->userId,
			$subscription->accountDid,
			$subscription->labelerDid,
		)] = $subscription;
	}

	public function deleteSubscription(string $userId, ?string $accountDid, string $labelerDid): void
	{
		foreach ($this->subscriptions as $key => $subscription) {
			if ($subscription->userId !== $userId || $subscription->labelerDid !== $labelerDid) {
				continue;
			}

			if ($accountDid !== null && $subscription->accountDid !== $accountDid) {
				continue;
			}

			unset($this->subscriptions[$key]);
		}
	}

	public function preferences(string $userId, ?string $accountDid = null): array
	{
		$matches = [];
		foreach ($this->preferences as $preference) {
			if ($preference->userId !== $userId) {
				continue;
			}

			if ($accountDid !== null && $preference->accountDid !== $accountDid) {
				continue;
			}

			$matches[] = $preference;
		}

		usort($matches, static function (AtprotoLabelPreference $a, AtprotoLabelPreference $b): int {
			$wildcard = ($a->labelValue === AtprotoLabelPreference::WILDCARD ? 1 : 0)
				<=> ($b->labelValue === AtprotoLabelPreference::WILDCARD ? 1 : 0);
			if ($wildcard !== 0) {
				return $wildcard;
			}

			return $b->updatedAt <=> $a->updatedAt;
		});

		return $matches;
	}

	public function findPreference(
		string $userId,
		string $accountDid,
		string $labelValue,
	): ?AtprotoLabelPreference {
		return $this->preferences[$this->preferenceKey($userId, $accountDid, $labelValue)] ?? null;
	}

	public function savePreference(AtprotoLabelPreference $preference): void
	{
		$this->preferences[$this->preferenceKey(
			$preference->userId,
			$preference->accountDid,
			$preference->labelValue,
		)] = $preference;
	}

	public function deletePreference(string $userId, ?string $accountDid, string $labelValue): void
	{
		foreach ($this->preferences as $key => $preference) {
			if ($preference->userId !== $userId || $preference->labelValue !== $labelValue) {
				continue;
			}

			if ($accountDid !== null && $preference->accountDid !== $accountDid) {
				continue;
			}

			unset($this->preferences[$key]);
		}
	}

	private function subscriptionKey(string $userId, string $accountDid, string $labelerDid): string
	{
		return $userId . '|' . $accountDid . '|' . $labelerDid;
	}

	private function preferenceKey(string $userId, string $accountDid, string $labelValue): string
	{
		return $userId . '|' . $accountDid . '|' . $labelValue;
	}
}
