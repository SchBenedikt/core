<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * The stored preview of the first link in one revision of a post.
 *
 * The card is keyed by post, revision and normalized URL: an edit produces a
 * new revision, so a stale card can never be presented for content that no
 * longer contains the link. Only text is stored; a preview image is an
 * attachment id resolved through the media service, never a remote URL the
 * client would load directly.
 */
final readonly class LinkCard
{
	public const MAX_URL_LENGTH = 2048;

	public const MAX_TITLE_LENGTH = 500;

	public const MAX_DESCRIPTION_LENGTH = 2000;

	public function __construct(
		public string $postId,
		public int $revision,
		public string $url,
		public DateTimeImmutable $fetchedAt,
		public ?string $title = null,
		public ?string $description = null,
		public ?string $imageAttachmentId = null,
	) {
		if (trim($postId) === '') {
			throw new InvalidArgumentException('A link card needs a post id.');
		}

		if ($revision < 1) {
			throw new InvalidArgumentException('A link card revision starts at 1.');
		}

		if (trim($url) === '' || mb_strlen($url) > self::MAX_URL_LENGTH) {
			throw new InvalidArgumentException('A link card needs a usable URL.');
		}

		foreach (['title' => self::MAX_TITLE_LENGTH, 'description' => self::MAX_DESCRIPTION_LENGTH] as $field => $max) {
			$value = $this->{$field};
			if ($value !== null && mb_strlen($value) > $max) {
				throw new InvalidArgumentException('The link card ' . $field . ' is too long.');
			}
		}
	}
}
