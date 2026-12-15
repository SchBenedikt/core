<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Favourite and bookmark writes on local posts, shared by the neutral
 * API routes and the Mastodon compatibility endpoints. Both actions
 * are idempotent per (user, post): repeating a favourite or bookmark
 * is a no-op success, and removing an absent row is too. Favourites
 * notify the author; bookmarks stay private and never notify.
 */
final class FavouriteBookmarkService
{
	public function __construct(
		private readonly PostService $posts,
		private readonly ?FavouriteRepository $favourites,
		private readonly ?BookmarkRepository $bookmarks,
		private readonly ?NotificationService $notifications = null,
		private readonly ?Clock $clock = null,
	) {
	}

	public function favourite(string $userId, string $postId): Post
	{
		$post = $this->posts->getVisible($postId, $userId);
		$favourites = $this->requireFavourites();

		try {
			$favourites->insert(new Favourite(
				userId: $userId,
				postId: $post->id,
				createdAt: $this->now(),
			));
		} catch (DatabaseException $exception) {
			if (!$favourites->exists($userId, $post->id)) {
				throw $exception;
			}
		}

		if ($post->authorId !== $userId) {
			$this->notifications?->recordFavourite($post->authorId, $userId, $post->id);
		}

		return $post;
	}

	public function unfavourite(string $userId, string $postId): Post
	{
		$post = $this->posts->getVisible($postId, $userId);
		$this->requireFavourites()->remove($userId, $post->id);

		return $post;
	}

	public function bookmark(string $userId, string $postId): Post
	{
		$post = $this->posts->getVisible($postId, $userId);
		$bookmarks = $this->requireBookmarks();

		try {
			$bookmarks->insert(new Bookmark(
				userId: $userId,
				postId: $post->id,
				createdAt: $this->now(),
			));
		} catch (DatabaseException $exception) {
			if (!$bookmarks->exists($userId, $post->id)) {
				throw $exception;
			}
		}

		return $post;
	}

	public function unbookmark(string $userId, string $postId): Post
	{
		$post = $this->posts->getVisible($postId, $userId);
		$this->requireBookmarks()->remove($userId, $post->id);

		return $post;
	}

	private function requireFavourites(): FavouriteRepository
	{
		if ($this->favourites === null) {
			throw new ConfigurationException('Favourite storage is not configured.');
		}

		return $this->favourites;
	}

	private function requireBookmarks(): BookmarkRepository
	{
		if ($this->bookmarks === null) {
			throw new ConfigurationException('Bookmark storage is not configured.');
		}

		return $this->bookmarks;
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
	}
}
