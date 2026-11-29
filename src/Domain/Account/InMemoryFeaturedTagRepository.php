<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use DateTimeImmutable;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function strcmp;
use function usort;

/**
 * Featured hashtags in memory.
 *
 * The key mirrors the SQL primary key so the two repositories share the same
 * idempotency and ordering semantics.
 */
final class InMemoryFeaturedTagRepository implements FeaturedTagRepository
{
	/**
	 * @var array<string, FeaturedTag>
	 */
	private array $tags = [];

	public function feature(string $accountId, string $tag, DateTimeImmutable $featuredAt): bool
	{
		$key = $this->key($accountId, $tag);
		if (isset($this->tags[$key])) {
			return false;
		}

		$this->tags[$key] = new FeaturedTag($accountId, $tag, $featuredAt);

		return true;
	}

	public function unfeature(string $accountId, string $tag): bool
	{
		$key = $this->key($accountId, $tag);
		if (!isset($this->tags[$key])) {
			return false;
		}

		unset($this->tags[$key]);

		return true;
	}

	public function find(string $accountId, string $tag): ?FeaturedTag
	{
		return $this->tags[$this->key($accountId, $tag)] ?? null;
	}

	public function count(string $accountId): int
	{
		return count(array_filter(
			$this->tags,
			static fn (FeaturedTag $featured): bool => $featured->accountId === $accountId,
		));
	}

	public function list(string $accountId): array
	{
		$tags = array_values(array_filter(
			$this->tags,
			static fn (FeaturedTag $featured): bool => $featured->accountId === $accountId,
		));

		usort(
			$tags,
			static fn (FeaturedTag $left, FeaturedTag $right): int => ($left->featuredAt <=> $right->featuredAt)
				?: strcmp($left->tag, $right->tag),
		);

		return $tags;
	}

	public function tags(string $accountId): array
	{
		return array_map(
			static fn (FeaturedTag $featured): string => $featured->tag,
			$this->list($accountId),
		);
	}

	private function key(string $accountId, string $tag): string
	{
		return $accountId . "\0" . $tag;
	}
}
