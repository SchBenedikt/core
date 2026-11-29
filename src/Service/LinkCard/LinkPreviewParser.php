<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\LinkCard;

use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\LinkCard\LinkExtractor;
use AlohaSocial\Core\Domain\LinkCard\LinkPreviewMetadata;

use function html_entity_decode;
use function is_string;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function strlen;
use function strip_tags;
use function strtolower;
use function substr;
use function trim;

use const CASE_LOWER;
use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * Reads OpenGraph, Twitter Card and plain HTML metadata out of a bounded
 * document.
 *
 * There is no DOM extension in the core's requirements, so the scan is
 * deliberately narrow: meta tags inside the head (or the first bytes of the
 * body when no head is present) and the document title. Attribute values are
 * entity-decoded and tag-stripped, so stored text can never carry markup.
 * The input is already byte-bounded by the fetcher; the head slice adds a
 * second bound for documents with pathological heads.
 */
final class LinkPreviewParser
{
	private const MAX_SCAN_BYTES = 262_144;

	public static function parse(string $html, string $pageUrl): ?LinkPreviewMetadata
	{
		$html = substr($html, 0, self::MAX_SCAN_BYTES);

		$head = self::head($html);
		$meta = self::metaTags($head);

		$title = self::firstMeta($meta, ['og:title', 'twitter:title'])
			?? self::documentTitle($head);
		$description = self::firstMeta($meta, [
			'og:description',
			'twitter:description',
			'description',
		]);
		$image = self::imageUrl($meta, $pageUrl);

		$metadata = new LinkPreviewMetadata(
			title: $title === null ? null : self::truncate($title, LinkCard::MAX_TITLE_LENGTH),
			description: $description === null ? null : self::truncate($description, LinkCard::MAX_DESCRIPTION_LENGTH),
			imageUrl: $image,
		);

		return $metadata->isEmpty() ? null : $metadata;
	}

	private static function head(string $html): string
	{
		if (preg_match('~<head\b[^>]*>(.*?)</head\s*>~is', $html, $match) === 1) {
			return $match[1];
		}

		// No head element: metadata still lives near the top of the document.
		return substr($html, 0, 65_536);
	}

	/**
	 * @return array<string, string>
	 */
	private static function metaTags(string $html): array
	{
		if (preg_match_all('~<meta\b[^>]*>~i', $html, $tags) === false) {
			return [];
		}

		$meta = [];
		foreach ($tags[0] as $tag) {
			$attributes = self::attributes($tag);
			if ($attributes === []) {
				continue;
			}

			$key = $attributes['property'] ?? $attributes['name'] ?? null;
			$content = $attributes['content'] ?? null;
			if (!is_string($key) || !is_string($content)) {
				continue;
			}

			$key = strtolower(trim($key));
			if ($key === '' || isset($meta[$key])) {
				continue;
			}

			$meta[$key] = self::clean($content);
		}

		return $meta;
	}

	/**
	 * @param array<string, string> $meta
	 * @param list<string>          $keys in priority order
	 */
	private static function firstMeta(array $meta, array $keys): ?string
	{
		foreach ($keys as $key) {
			$value = $meta[$key] ?? null;
			if (is_string($value) && $value !== '') {
				return $value;
			}
		}

		return null;
	}

	/**
	 * @param array<string, string> $meta
	 */
	private static function imageUrl(array $meta, string $pageUrl): ?string
	{
		foreach (['og:image', 'og:image:url', 'twitter:image', 'twitter:image:src'] as $key) {
			$value = $meta[$key] ?? null;
			if (is_string($value) && $value !== '') {
				return LinkExtractor::resolve($pageUrl, $value);
			}
		}

		return null;
	}

	private static function documentTitle(string $html): ?string
	{
		if (preg_match('~<title\b[^>]*>(.*?)</title\s*>~is', $html, $match) !== 1) {
			return null;
		}

		$title = self::clean($match[1]);

		return $title === '' ? null : $title;
	}

	/**
	 * @return array<string, string> lowercased attribute name => raw value
	 */
	private static function attributes(string $tag): array
	{
		if (preg_match_all(
			'~([\w:-]+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~',
			$tag,
			$matches,
			PREG_SET_ORDER,
		) === false) {
			return [];
		}

		$attributes = [];
		foreach ($matches as $match) {
			$name = strtolower($match[1]);
			$value = $match[2];
			$length = strlen($value);
			if ($length >= 2
				&& (($value[0] === '"' && $value[$length - 1] === '"')
					|| ($value[0] === "'" && $value[$length - 1] === "'"))
			) {
				$value = substr($value, 1, -1);
			}

			$attributes[$name] = $value;
		}

		return $attributes;
	}

	private static function clean(string $value): string
	{
		$decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$stripped = strip_tags($decoded);
		$collapsed = preg_replace('~\s+~u', ' ', $stripped) ?? '';

		return trim($collapsed);
	}

	private static function truncate(string $value, int $max): string
	{
		return mb_strlen($value) > $max ? trim(mb_substr($value, 0, $max)) : $value;
	}
}
