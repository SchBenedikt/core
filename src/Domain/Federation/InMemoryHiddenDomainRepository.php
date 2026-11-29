<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;

use function array_map;
use function array_values;
use function sort;
use function usort;

/**
 * Private per-user domain hides in memory, for tests and the demo.
 */
final class InMemoryHiddenDomainRepository implements HiddenDomainRepository
{
	/**
	 * @var array<string, HiddenDomain>
	 */
	private array $hides = [];

	public function save(HiddenDomain $hidden): void
	{
		$this->hides[$this->key($hidden->userId, $hidden->domain)] = $hidden;
	}

	public function remove(string $userId, string $domain): bool
	{
		$key = $this->key($userId, $domain);
		if (!isset($this->hides[$key])) {
			return false;
		}

		unset($this->hides[$key]);

		return true;
	}

	public function find(string $userId, string $domain): ?HiddenDomain
	{
		return $this->hides[$this->key($userId, $domain)] ?? null;
	}

	public function forUser(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeDomain = null,
	): array {
		$hides = [];
		foreach ($this->hides as $hidden) {
			if ($hidden->userId !== $userId) {
				continue;
			}

			if ($before !== null) {
				$created = $hidden->createdAt->getTimestamp();
				$cursor = $before->getTimestamp();
				if ($created > $cursor
					|| ($created === $cursor && $hidden->domain >= ($beforeDomain ?? ''))
				) {
					continue;
				}
			}

			$hides[] = $hidden;
		}

		usort(
			$hides,
			static fn (HiddenDomain $a, HiddenDomain $b): int => $b->createdAt <=> $a->createdAt
				?: ($b->domain <=> $a->domain),
		);

		return array_slice($hides, 0, max(1, $limit));
	}

	public function domainsFor(string $userId): array
	{
		return array_values(array_map(
			static fn (HiddenDomain $hidden): string => $hidden->domain,
			array_values(array_filter(
				$this->hides,
				static fn (HiddenDomain $hidden): bool => $hidden->userId === $userId,
			)),
		));
	}

	public function userIdsForDomain(string $domain): array
	{
		$userIds = array_values(array_map(
			static fn (HiddenDomain $hidden): string => $hidden->userId,
			array_values(array_filter(
				$this->hides,
				static fn (HiddenDomain $hidden): bool => $hidden->domain === $domain,
			)),
		));
		sort($userIds);

		return $userIds;
	}

	private function key(string $userId, string $domain): string
	{
		return $userId . '|' . $domain;
	}
}
