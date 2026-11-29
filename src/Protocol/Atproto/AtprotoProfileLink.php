<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use InvalidArgumentException;

use function filter_var;
use function is_string;
use function mb_strlen;
use function parse_url;
use function preg_match_all;
use function strlen;
use function strtolower;
use function trim;

/**
 * One ordered link a host wants shown on its AT Protocol profile.
 *
 * The lexicon stores each link as its own `app.bsky.actor.link` record and the
 * profile record's `links` field pins the records to show, in display order.
 * This value object is caller input: the URL must be a trimmed HTTPS URL and
 * the optional title obeys the link record's bounds. The icon's media type and
 * size are checked by the publishing service, exactly like the avatar and
 * banner, so a refused icon produces a stable rejection reason.
 */
final readonly class AtprotoProfileLink
{
	public const MAX_URL_LENGTH = 2048;

	public const MAX_TITLE_LENGTH = 320;

	public const MAX_TITLE_GRAPHEMES = 40;

	/**
	 * The `app.bsky.actor.link` lexicon caps `icon` at 100000 bytes and
	 * accepts JPEG, PNG and WebP.
	 */
	public const MAX_ICON_BYTES = 100_000;

	public string $url;

	public ?string $title;

	public function __construct(
		string $url,
		?string $title = null,
		public ?AtprotoMedia $icon = null,
	) {
		$url = trim($url);
		if ($url === ''
			|| strlen($url) > self::MAX_URL_LENGTH
			|| !self::isHttpsUrl($url)
		) {
			throw new InvalidArgumentException('A profile link needs a valid HTTPS URL.');
		}

		$this->url = $url;

		if ($title === null) {
			$this->title = null;
		} else {
			$title = trim($title);
			if ($title === ''
				|| mb_strlen($title) > self::MAX_TITLE_LENGTH
				|| self::graphemes($title) > self::MAX_TITLE_GRAPHEMES
			) {
				throw new InvalidArgumentException('A profile link title is longer than the lexicon allows.');
			}

			$this->title = $title;
		}
	}

	private static function isHttpsUrl(string $value): bool
	{
		$scheme = parse_url($value, PHP_URL_SCHEME);
		$host = parse_url($value, PHP_URL_HOST);

		return filter_var($value, FILTER_VALIDATE_URL) !== false
			&& is_string($scheme)
			&& is_string($host)
			&& $host !== ''
			&& strtolower($scheme) === 'https';
	}

	private static function graphemes(string $value): int
	{
		$count = preg_match_all('/\X/u', $value);

		return $count === false ? PHP_INT_MAX : $count;
	}
}
