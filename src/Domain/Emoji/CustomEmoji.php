<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Emoji;

use InvalidArgumentException;

use function mb_strlen;
use function preg_match;

/**
 * One instance-owned custom emoji.
 *
 * The shortcode is the bare picker name (`party_parrot`), never the
 * colon-wrapped form content carries. `visibleInPicker` only controls whether
 * the emoji is offered by picker/catalog endpoints; rendering follows the
 * shortcode wherever it is written, so a hidden emoji still federates and
 * still resolves to its image. `attachmentId` points at the media-pipeline
 * copy of the image, which keeps the bytes validated, deduplicated and free
 * of remote tracking.
 */
final readonly class CustomEmoji
{
	public const MAX_SHORTCODE_LENGTH = 50;

	public const MAX_CATEGORY_LENGTH = 64;

	/** Bare picker names only: no colons, no @host suffix, no markup. */
	private const SHORTCODE = '/^[A-Za-z0-9_]{1,' . self::MAX_SHORTCODE_LENGTH . '}$/';

	public string $shortcode;

	public ?string $category;

	public bool $visibleInPicker;

	public string $attachmentId;

	public function __construct(
		string $shortcode,
		?string $category,
		bool $visibleInPicker,
		string $attachmentId,
	) {
		$shortcode = trim($shortcode);
		if (preg_match(self::SHORTCODE, $shortcode) !== 1) {
			throw new InvalidArgumentException(
				'A custom emoji shortcode must be 1-' . self::MAX_SHORTCODE_LENGTH . ' letters, digits or underscores.',
			);
		}

		$category = $category === null ? null : trim($category);
		if ($category === '') {
			$category = null;
		}
		if ($category !== null && mb_strlen($category) > self::MAX_CATEGORY_LENGTH) {
			throw new InvalidArgumentException('A custom emoji category is too long.');
		}

		$attachmentId = trim($attachmentId);
		if ($attachmentId === '') {
			throw new InvalidArgumentException('A custom emoji needs an image attachment.');
		}

		$this->shortcode = $shortcode;
		$this->category = $category;
		$this->visibleInPicker = $visibleInPicker;
		$this->attachmentId = $attachmentId;
	}

	/**
	 * Whether `:name:`-style content tokens may reference this emoji.
	 *
	 * Only bare shortcodes match: `:party_parrot:` resolves, while
	 * `:party_parrot@remote.example:` names a remote origin's emoji and must
	 * not be claimed by the local catalog.
	 */
	public static function matchesContentToken(string $token): bool
	{
		return preg_match(self::SHORTCODE, $token) === 1;
	}
}
