<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;

/**
 * Whether a feed marker's anchor still points at a live post.
 *
 * Anchors may name local posts or imported remote activities; both stores
 * keep deleted rows, so a deletion is provable while an id the core never
 * stored — a notification id, a filtered-out post — stays "not deleted".
 */
final class FeedAnchorProbe
{
	public function __construct(
		private readonly PostRepository $posts,
		private readonly ?RemotePostRepository $remotePosts = null,
	) {
	}

	/**
	 * True only when the id provably names a deleted post. An unknown id is
	 * not a deletion: feeds legitimately anchor on objects the core does not
	 * store, and clearing those markers would lose real read positions.
	 */
	public function isDeleted(string $postId): bool
	{
		$post = $this->posts->find($postId);
		if ($post !== null) {
			return $post->isDeleted();
		}

		$remote = $this->remotePosts?->findByActivityId($postId);

		return $remote !== null && $remote->deletedAt !== null;
	}
}
