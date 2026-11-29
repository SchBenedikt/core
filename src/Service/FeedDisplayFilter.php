<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;

use function array_filter;
use function array_values;
use function explode;
use function in_array;
use function strtolower;

/**
 * Applies a reader's source and language display filters to timeline rows.
 *
 * These are display choices, never authorization: every row reaching this
 * filter has already passed visibility, block, mute and moderation checks,
 * and a filtered row is hidden from this reader's page only — it stays
 * stored, still reachable by direct link and still counted everywhere else.
 *
 * Sources split on the storage boundary the rows actually carry: a local
 * `Post` is `local`, a stored federated `RemotePost` is `remote`. Protocol
 * (ActivityPub vs AT Protocol) is not recorded reliably enough to filter
 * on, so it is deliberately not a source value.
 *
 * Languages match on the primary subtag, the same rule the federated
 * trending feed uses: a reader asking for `pt` sees `pt` and `pt-BR` rows.
 * A row with no proven language never matches an active language filter —
 * guessing would leak content the reader asked to exclude.
 */
final class FeedDisplayFilter
{
	/**
	 * Whether one timeline row survives the reader's source/language filter.
	 * An empty `$languages` list means no language filtering; `$sources`
	 * must be a non-empty subset of the values FeedPreference accepts.
	 *
	 * @param list<string> $sources
	 * @param list<string> $languages
	 */
	public static function rowAllowed(Post|RemotePost $post, array $sources, array $languages): bool
	{
		$source = $post instanceof Post
			? FeedPreference::SOURCE_LOCAL
			: FeedPreference::SOURCE_REMOTE;

		if (!in_array($source, $sources, true)) {
			return false;
		}

		$language = $post instanceof Post ? $post->language : $post->metadata?->language;

		return self::languageAllowed($language, $languages);
	}

	/**
	 * The same rule for a home-timeline entry, which carries its source and
	 * language as fields rather than as a Post/RemotePost object.
	 *
	 * @param list<string> $sources
	 * @param list<string> $languages
	 */
	public static function entryAllowed(TimelineEntry $entry, array $sources, array $languages): bool
	{
		if (!in_array($entry->source, $sources, true)) {
			return false;
		}

		return self::languageAllowed($entry->language, $languages);
	}

	/**
	 * @param list<Post|RemotePost> $posts
	 * @param list<string>          $sources
	 * @param list<string>          $languages
	 *
	 * @return list<Post|RemotePost>
	 */
	public static function rows(array $posts, array $sources, array $languages): array
	{
		return array_values(array_filter(
			$posts,
			static fn (Post|RemotePost $post): bool => self::rowAllowed($post, $sources, $languages),
		));
	}

	/**
	 * @param list<TimelineEntry> $entries
	 * @param list<string>        $sources
	 * @param list<string>        $languages
	 *
	 * @return list<TimelineEntry>
	 */
	public static function entries(array $entries, array $sources, array $languages): array
	{
		return array_values(array_filter(
			$entries,
			static fn (TimelineEntry $entry): bool => self::entryAllowed($entry, $sources, $languages),
		));
	}

	/**
	 * Primary-subtag membership: `pt` covers `pt` and `pt-BR`, never `en`.
	 * An empty wanted list disables the filter; an unknown post language
	 * never matches an active one.
	 *
	 * @param list<string> $wanted normalized lowercase tags
	 */
	public static function languageAllowed(?string $postLanguage, array $wanted): bool
	{
		if ($wanted === []) {
			return true;
		}

		if ($postLanguage === null || $postLanguage === '') {
			return false;
		}

		$primary = explode('-', strtolower($postLanguage))[0];
		foreach ($wanted as $tag) {
			if (explode('-', strtolower($tag))[0] === $primary) {
				return true;
			}
		}

		return false;
	}
}
