<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Storage of the custom emoji tags remote objects advertise.
 *
 * Writes are wholesale per activity: an import or revision replaces the tag
 * set, which keeps re-deliveries idempotent without per-tag bookkeeping.
 * Reads are batched by activity id because timelines hydrate a page at once.
 */
interface RemoteEmojiRepository
{
	public const MAX_TAGS_PER_ACTIVITY = 32;

	/**
	 * Replaces the stored emoji tags of one activity.
	 *
	 * An empty list clears them — an Update that drops every Emoji tag must
	 * not leave stale shortcodes rendering. The caller must keep the list
	 * within {@see MAX_TAGS_PER_ACTIVITY}.
	 *
	 * @param list<RemoteEmojiTag> $tags
	 *
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException
	 */
	public function replaceForActivity(string $activityId, array $tags): void;

	/**
	 * The tags of one activity in stored order.
	 *
	 * @return list<RemoteEmojiTag>
	 */
	public function forActivity(string $activityId): array;

	/**
	 * Tags keyed by activity id, in stored order per activity.
	 *
	 * @param list<string> $activityIds
	 *
	 * @return array<string, list<RemoteEmojiTag>> unknown ids are absent
	 */
	public function forActivities(array $activityIds): array;

	/**
	 * The subset of the given attachment ids that a stored emoji tag still
	 * references as its imported icon. Cleanup uses this so a live emoji
	 * image is not collected as an orphan upload.
	 *
	 * @param list<string> $attachmentIds
	 *
	 * @return list<string>
	 */
	public function referencedAttachmentIds(array $attachmentIds): array;
}
