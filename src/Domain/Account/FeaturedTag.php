<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function preg_match;

/**
 * One hashtag pinned to one local account's profile.
 *
 * Featured tags are public profile metadata: every reader of the account sees
 * them, unlike private followed hashtags. The tag is already normalized by
 * the caller: lower-case, no leading `#`, and only letters, digits and
 * underscores. Featuring is idempotent by `(account, tag)`.
 */
final readonly class FeaturedTag
{
	public const MAX_ACCOUNT_LENGTH = 255;

	public const MAX_TAG_LENGTH = 100;

	/**
	 * Mastodon's `accounts.max_featured_tags` default. The curated list stays
	 * small enough that a profile read is one bounded query.
	 */
	public const MAX_PER_ACCOUNT = 10;

	public function __construct(
		public string $accountId,
		public string $tag,
		public DateTimeImmutable $featuredAt,
	) {
		if ($accountId === '' || mb_strlen($accountId) > self::MAX_ACCOUNT_LENGTH) {
			throw new InvalidArgumentException('A featured tag needs an account id of at most 255 characters.');
		}

		if (
			$tag === ''
			|| mb_strlen($tag) > self::MAX_TAG_LENGTH
			|| preg_match('/^[\p{L}\p{N}_]+$/u', $tag) !== 1
		) {
			throw new InvalidArgumentException('A featured tag needs a normalized tag of at most 100 characters.');
		}
	}

	/**
	 * @return array{tag: string, featured_at: string}
	 */
	public function toArray(): array
	{
		return [
			'tag' => $this->tag,
			'featured_at' => Time::format($this->featuredAt),
		];
	}
}
