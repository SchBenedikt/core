<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Per-account read anchor for one named feed.
 *
 * The anchor is the last post the reader saw in that feed; everything newer
 * is "unread". It only ever moves forward — a client that wants to re-read
 * clears the marker explicitly instead of rewinding it.
 */
final readonly class FeedMarker
{
	public const MAX_FEED_LENGTH = 64;

	public const MAX_POST_ID_LENGTH = 512;

	public function __construct(
		public string $id,
		public string $userId,
		public string $feed,
		public string $anchorPostId,
		public DateTimeImmutable $anchorAt,
		public DateTimeImmutable $updatedAt,
	) {
		if ($id === '' || $userId === '' || $feed === '' || strlen($feed) > self::MAX_FEED_LENGTH) {
			throw new InvalidArgumentException('A feed marker needs a user and a bounded feed name.');
		}

		if ($anchorPostId === '' || strlen($anchorPostId) > self::MAX_POST_ID_LENGTH) {
			throw new InvalidArgumentException('A feed marker needs a bounded anchor post id.');
		}
	}

	public static function idFor(string $userId, string $feed): string
	{
		return 'feed-' . substr(hash('sha256', $userId . "\0" . $feed), 0, 32);
	}
}
