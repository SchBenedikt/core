<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Emoji;

use function array_keys;
use function count;
use function preg_match_all;

/**
 * Extracts custom-emoji shortcode tokens from plain post content.
 *
 * Content stores `:shortcode:` literally; this is the one scan both the API
 * projection and federation serialization use, so a shortcode renders and
 * federates under exactly the same rules. A token may carry an `@host`
 * suffix (`:wave@remote.example:`), which marks it as belonging to a remote
 * origin and never matches the local catalog.
 */
final class EmojiShortcodes
{
	public const MAX_PER_POST = 50;

	/**
	 * @return list<string> distinct tokens in first-occurrence order; each
	 *         entry is the bare name (`wave`) or the namespaced form
	 *         (`wave@remote.example`), without colons
	 */
	public static function extract(string $content): array
	{
		$matched = preg_match_all(
			'/(?<![A-Za-z0-9_:]):(?:[A-Za-z0-9_]{1,' . CustomEmoji::MAX_SHORTCODE_LENGTH . '}(?:@[A-Za-z0-9._-]+)?):(?![A-Za-z0-9_:])/',
			$content,
			$matches,
		);

		if ($matched === false || $matched === 0) {
			return [];
		}

		$tokens = [];
		foreach ($matches[0] as $occurrence) {
			$token = substr($occurrence, 1, -1);
			if (isset($tokens[$token])) {
				continue;
			}

			$tokens[$token] = true;
			if (count($tokens) >= self::MAX_PER_POST) {
				break;
			}
		}

		return array_keys($tokens);
	}
}
