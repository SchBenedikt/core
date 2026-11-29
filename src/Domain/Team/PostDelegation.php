<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * The preserved author identity of a post published through a team account.
 *
 * The post's `authorId` is the team actor so followers, timelines and the
 * ActivityPub document all see the shared identity; this row records which
 * human member actually wrote it, so moderation and "posted by" surfaces can
 * still name the person. One post delegates at most once.
 */
final readonly class PostDelegation
{
	public function __construct(
		public string $postId,
		public string $teamId,
		public string $userId,
		public DateTimeImmutable $createdAt,
	) {
		if (trim($postId) === '' || mb_strlen($postId) > 64) {
			throw new InvalidArgumentException('A post delegation needs a bounded post id.');
		}

		foreach (['team id' => $teamId, 'user id' => $userId] as $label => $value) {
			if (trim($value) === '' || mb_strlen($value) > TeamAccount::MAX_ID_LENGTH) {
				throw new InvalidArgumentException('A post delegation needs a bounded ' . $label . '.');
			}
		}
	}
}
