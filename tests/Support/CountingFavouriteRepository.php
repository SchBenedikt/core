<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use DateTimeImmutable;

/** Delegating favourite repository that counts per-post vs batch counts. */
final class CountingFavouriteRepository implements FavouriteRepository
{
	public int $countForPostCalls = 0;

	public int $countsForPostsCalls = 0;

	private readonly InMemoryFavouriteRepository $inner;

	public function __construct()
	{
		$this->inner = new InMemoryFavouriteRepository();
	}

	public function resetCounts(): void
	{
		$this->countForPostCalls = 0;
		$this->countsForPostsCalls = 0;
	}

	public function insert(Favourite $favourite): void
	{
		$this->inner->insert($favourite);
	}

	public function remove(string $userId, string $postId): bool
	{
		return $this->inner->remove($userId, $postId);
	}

	public function exists(string $userId, string $postId): bool
	{
		return $this->inner->exists($userId, $postId);
	}

	public function countForPost(string $postId): int
	{
		++$this->countForPostCalls;

		return $this->inner->countForPost($postId);
	}

	public function countsForPosts(array $postIds): array
	{
		++$this->countsForPostsCalls;

		return $this->inner->countsForPosts($postIds);
	}

	public function existsForPosts(string $userId, array $postIds): array
	{
		return $this->inner->existsForPosts($userId, $postIds);
	}

	public function forPost(string $postId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		return $this->inner->forPost($postId, $limit, $before);
	}
}
