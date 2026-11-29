<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Tagging;

use DateTimeImmutable;

/**
 * Persistence of the accounts named in a post's photo.
 *
 * The (post, subject) pair is the identity of a tag: writing the same list
 * twice is a no-op, and removing a name that was never there answers false
 * rather than failing.
 */
interface PhotoTagRepository
{
	/**
	 * Replaces the post's whole tag list with `$tags`.
	 *
	 * Whole-list semantics are what make a client that re-sends its list on
	 * every edit idempotent: names absent from `$tags` are untagged. The
	 * delete and the inserts are one atomic change.
	 *
	 * @param list<PhotoTag> $tags
	 */
	public function replaceForPost(string $postId, array $tags): void;

	/**
	 * Every account named in the post, oldest first.
	 *
	 * @return list<PhotoTag>
	 */
	public function tagsForPost(string $postId): array;

	/**
	 * Removes one name from the post.
	 *
	 * @return bool whether a tag row was actually removed
	 */
	public function remove(string $postId, string $subject): bool;

	/**
	 * The tag rows naming `$subject`, newest first.
	 *
	 * Rows, not posts: the caller decides which of the posts its reader may
	 * see, so a page can be short without pretending to be the last.
	 * `$before`/`$beforePostId` page strictly older than that tag row.
	 *
	 * @return list<PhotoTag>
	 */
	public function tagsForSubject(
		string $subject,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforePostId = null,
	): array;
}
