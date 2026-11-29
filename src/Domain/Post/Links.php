<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use function array_keys;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function mb_strlen;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

/**
 * Links in plain-text post content.
 *
 * Posts are plain text, so a link is whatever an `http(s)://` run the author
 * wrote. Extraction keeps the reference behaviour of the social app: the URL
 * runs to whitespace or a bracket/quote, then sentence punctuation and
 * unbalanced closing brackets are stripped, so `see (https://example.com/a).`
 * indexes `https://example.com/a` and not the period.
 *
 * Normalization is deliberately shallow — lowercase scheme and host, drop a
 * default port — because the link feed matches URLs exactly: two spellings of
 * the same page are two links, and guessing at equivalence (www, tracking
 * parameters, fragments) would merge pages the author did not merge.
 */
final class Links
{
	/** Distinct links one post may contribute to the index. */
	public const MAX_PER_POST = 10;

	/** Stored URL bound; longer links are still posts, just not feed entries. */
	public const MAX_URL_LENGTH = 1024;

	private const URL_PATTERN = '~\bhttps?://[^\s<>"]+~i';

	/** Trailing characters that end a sentence rather than a URL. */
	private const TRAILING = '.,;:!?\'"';

	/** Closing brackets that belong to the URL only if it opened them. */
	private const BRACKETS = [')' => '(', ']' => '[', '}' => '{'];

	/**
	 * @return list<string> normalized distinct links, first occurrence first
	 */
	public static function extract(string $content): array
	{
		$matched = preg_match_all(self::URL_PATTERN, $content, $matches);
		if ($matched === false || $matched === 0) {
			return [];
		}

		$links = [];
		foreach ($matches[0] as $match) {
			$normalized = self::normalize($match);
			if ($normalized === null || isset($links[$normalized])) {
				continue;
			}

			$links[$normalized] = true;
			if (count($links) >= self::MAX_PER_POST) {
				break;
			}
		}

		return array_keys($links);
	}

	/**
	 * The canonical stored form of one URL, or null when it is not a bounded
	 * absolute http(s) URL. Used both at index time and to normalize the
	 * `url` parameter of the link timeline, so the two always agree.
	 */
	public static function normalize(string $url): ?string
	{
		$url = self::stripTrailingPunctuation(trim($url));
		if ($url === '' || mb_strlen($url) > self::MAX_URL_LENGTH * 2) {
			return null;
		}

		// parse_url tolerates whitespace inside the authority on some drivers;
		// a link with whitespace was never one URL to begin with.
		if (preg_match('/\s/', $url) === 1) {
			return null;
		}

		$parts = parse_url($url);
		if (!is_array($parts)) {
			return null;
		}

		$scheme = $parts['scheme'] ?? null;
		$host = $parts['host'] ?? null;
		if (!is_string($scheme) || !is_string($host) || $host === '') {
			return null;
		}

		$scheme = strtolower($scheme);
		if ($scheme !== 'http' && $scheme !== 'https') {
			return null;
		}

		$port = $parts['port'] ?? null;
		$authority = '';
		if (isset($parts['user']) && is_string($parts['user'])) {
			$authority .= $parts['user'];
			if (isset($parts['pass']) && is_string($parts['pass'])) {
				$authority .= ':' . $parts['pass'];
			}
			$authority .= '@';
		}
		$authority .= strtolower($host);
		if (is_int($port) && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
			$authority .= ':' . $port;
		}

		$normalized = $scheme . '://' . $authority . ($parts['path'] ?? '')
			. (isset($parts['query']) && is_string($parts['query']) ? '?' . $parts['query'] : '')
			. (isset($parts['fragment']) && is_string($parts['fragment']) ? '#' . $parts['fragment'] : '');

		return mb_strlen($normalized) <= self::MAX_URL_LENGTH ? $normalized : null;
	}

	/**
	 * A URL runs to the end of the word, and the end of a word is where a
	 * sentence's punctuation begins. A closing bracket is kept only when the
	 * URL opened it, so `(see https://example.com/a_(b))` keeps its inner
	 * pair and loses the outer one.
	 */
	private static function stripTrailingPunctuation(string $url): string
	{
		while ($url !== '') {
			$last = substr($url, -1);

			if (str_contains(self::TRAILING, $last)) {
				$url = substr($url, 0, -1);
				continue;
			}

			if (isset(self::BRACKETS[$last])
				&& substr_count($url, self::BRACKETS[$last]) < substr_count($url, $last)) {
				$url = substr($url, 0, -1);
				continue;
			}

			break;
		}

		return $url;
	}
}
