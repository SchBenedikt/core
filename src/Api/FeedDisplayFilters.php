<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;

use function explode;
use function implode;
use function in_array;
use function is_string;
use function strtolower;
use function trim;

/**
 * Resolves the source and language filters one timeline request runs with.
 *
 * Precedence mirrors FeedReplyMode: an explicit query parameter wins, then
 * the reader's stored preference, then the historical default — every
 * source visible, every language shown. Anonymous readers have no stored
 * preference but may still pass the parameters.
 *
 * `sources` takes a comma-separated subset of `local,remote`; `lang` takes
 * a comma-separated list of BCP 47 tags and matches on the primary subtag.
 */
final class FeedDisplayFilters
{
	/**
	 * @return list<string>
	 */
	public static function sources(Request $request, ?FeedPreference $stored): array
	{
		$param = $request->queryParam('sources');
		if ($param === null) {
			return $stored?->sources ?? FeedPreference::SOURCES;
		}

		$sources = [];
		foreach (explode(',', $param) as $part) {
			$source = strtolower(trim($part));
			if ($source === '') {
				continue;
			}

			if (!in_array($source, FeedPreference::SOURCES, true)) {
				throw HttpException::validationFailed([
					'sources' => 'Use a comma-separated subset of ' . implode(', ', FeedPreference::SOURCES) . '.',
				]);
			}

			$sources[$source] = true;
		}

		if ($sources === []) {
			throw HttpException::validationFailed([
				'sources' => 'Use a comma-separated subset of ' . implode(', ', FeedPreference::SOURCES) . '.',
			]);
		}

		return FeedPreference::normalizeSources(array_keys($sources));
	}

	/**
	 * @return list<string>
	 */
	public static function languages(Request $request, ?FeedPreference $stored): array
	{
		$param = $request->queryParam('lang');
		if ($param === null) {
			return $stored?->languages ?? [];
		}

		$languages = [];
		foreach (explode(',', $param) as $part) {
			$tag = strtolower(trim($part));
			if ($tag !== '' && is_string($tag)) {
				$languages[$tag] = true;
			}
		}

		try {
			return FeedPreference::normalizeLanguages(array_keys($languages));
		} catch (\InvalidArgumentException) {
			throw HttpException::validationFailed([
				'lang' => 'Use a comma-separated list of valid language tags.',
			]);
		}
	}
}
