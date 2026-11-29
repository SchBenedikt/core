<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

/**
 * Link preview cards, one row per (post, revision, normalized URL).
 *
 * Reads are batched by post id because feeds hydrate a page of posts in one
 * query; writes are upserts so a retried job cannot duplicate a card.
 */
interface LinkCardRepository
{
	public function put(LinkCard $card): void;

	/**
	 * The current card of each post, keyed by post id.
	 *
	 * When several revisions have rows (a job raced an edit), the highest
	 * revision wins; the write path removes older revisions on edit.
	 *
	 * @param list<string> $postIds
	 *
	 * @return array<string, LinkCard>
	 */
	public function forPosts(array $postIds): array;

	/**
	 * Removes every card of a post. Used on edit and delete.
	 */
	public function removeForPost(string $postId): void;

	/**
	 * The subset of the given attachment ids that a card still references as
	 * its preview image. Cleanup uses this so a live card image is not
	 * collected as an orphan upload.
	 *
	 * @param list<string> $attachmentIds
	 *
	 * @return list<string>
	 */
	public function referencedImageIds(array $attachmentIds): array;
}
