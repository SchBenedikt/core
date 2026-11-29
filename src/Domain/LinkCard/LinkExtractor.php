<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

use function filter_var;
use function is_array;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function rtrim;
use function str_starts_with;
use function strrpos;
use function strlen;
use function strtolower;
use function substr;

use const FILTER_VALIDATE_URL;

/**
 * Finds and canonicalizes links in post text.
 *
 * Posts are plain text, so extraction is a bounded scan, not an HTML parse.
 * The same candidate rules as the AT Protocol facet builder apply: absolute
 * http(s) URLs only, no userinfo, bounded length. Normalization lowercases the
 * scheme and host and drops the fragment and default ports so two spellings
 * of one page share a card.
 */
final class LinkExtractor
{
	private const URL_PATTERN = '~https?://[^\s<>"\']+~iu';

	private const TRAILING_PUNCTUATION = '.,!?;:)]}\'"`';

	/**
	 * The first eligible link of a post body, normalized, or null.
	 */
	public static function first(string $content): ?string
	{
		if (preg_match_all(self::URL_PATTERN, $content, $matches) === false) {
			return null;
		}

		foreach ($matches[0] as $candidate) {
			$url = self::normalize(rtrim($candidate, self::TRAILING_PUNCTUATION));
			if ($url !== null) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * The canonical spelling of an absolute http(s) URL, or null when it is
	 * not a fetchable link.
	 */
	public static function normalize(string $url): ?string
	{
		$url = trim($url);
		if ($url === '' || strlen($url) > LinkCard::MAX_URL_LENGTH) {
			return null;
		}

		$parts = parse_url($url);
		if (!is_array($parts)
			|| !isset($parts['scheme'], $parts['host'])
			|| isset($parts['user'])
			|| isset($parts['pass'])
		) {
			return null;
		}

		$scheme = strtolower((string) $parts['scheme']);
		if ($scheme !== 'http' && $scheme !== 'https') {
			return null;
		}

		$host = strtolower((string) $parts['host']);
		if ($host === '') {
			return null;
		}

		$port = $parts['port'] ?? null;
		$defaultPort = $scheme === 'https' ? 443 : 80;
		if ($port === $defaultPort) {
			$port = null;
		}

		$normalized = $scheme . '://' . $host;
		if ($port !== null) {
			$normalized .= ':' . $port;
		}

		$path = (string) ($parts['path'] ?? '');
		$normalized .= $path === '' ? '/' : $path;
		if (isset($parts['query']) && $parts['query'] !== '') {
			$normalized .= '?' . $parts['query'];
		}

		return filter_var($normalized, FILTER_VALIDATE_URL) === false ? null : $normalized;
	}

	/**
	 * Resolves a possibly relative reference from a page against the page URL.
	 *
	 * Used for OpenGraph image URLs, which sites routinely publish relative.
	 * Only http(s) results are returned; anything else is not a preview image.
	 */
	public static function resolve(string $base, string $reference): ?string
	{
		$reference = trim($reference);
		if ($reference === '') {
			return null;
		}

		if (preg_match('#^https?://#i', $reference) === 1) {
			return self::normalize($reference);
		}

		// Any other scheme (javascript:, data:, mailto:) is not a relative
		// reference and must never become a preview target.
		if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $reference) === 1) {
			return null;
		}

		$baseParts = parse_url(self::normalize($base) ?? '');
		if (!is_array($baseParts) || !isset($baseParts['scheme'], $baseParts['host'])) {
			return null;
		}

		$origin = $baseParts['scheme'] . '://' . $baseParts['host']
			. (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');

		if (str_starts_with($reference, '//')) {
			return self::normalize($baseParts['scheme'] . ':' . $reference);
		}

		if (str_starts_with($reference, '/')) {
			return self::normalize($origin . $reference);
		}

		$path = (string) ($baseParts['path'] ?? '/');
		$slash = strrpos($path, '/');
		$directory = $slash === false ? '/' : substr($path, 0, $slash + 1);

		return self::normalize($origin . $directory . $reference);
	}
}
