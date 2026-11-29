<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Recommendation;

use InvalidArgumentException;

use function in_array;

/**
 * The stable explanation vocabulary carried on every {@see RecommendationItem}.
 *
 * A reason is a short machine-readable string a host can render or log
 * without parsing prose. The core ranker and diversifier emit only the
 * constants and constructors below; a host-supplied {@see RecommendationRanker}
 * may add its own namespaced reasons (for example `host:topic`) but must keep
 * them bounded and deterministic, because they are stored in snapshots and
 * shown to the reader.
 *
 * Reasons explain why an item ranked where it did; they are not a promise
 * about the underlying score and they never name another reader.
 */
final class RecommendationReason
{
	public const FRESH = 'fresh';

	public const ENGAGEMENT = 'engagement';

	public const RECENCY = 'recency';

	public const LANGUAGE_UNKNOWN = 'language:unknown';

	public const FEEDBACK_MORE = 'feedback:more';

	public const FEEDBACK_LESS = 'feedback:less';

	public const FEEDBACK_HIDE = 'feedback:hide';

	public const DIVERSITY_AUTHOR = 'diversity:author';

	public const DIVERSITY_DOMAIN = 'diversity:domain';

	public const DIVERSITY_PROTOCOL = 'diversity:protocol';

	public const DIVERSITY_TOPIC = 'diversity:topic';

	public const INTEREST_PREFIX = 'interest:';

	public const LANGUAGE_PREFIX = 'language:';

	public const SIGNAL_PREFIX = 'signal:';

	public const DIVERSITY_PREFIX = 'diversity:';

	private function __construct()
	{
	}

	/**
	 * The candidate carries a hashtag the reader listed as an interest.
	 */
	public static function interest(string $tag): string
	{
		return self::INTEREST_PREFIX . $tag;
	}

	/**
	 * The candidate's verified language matches one of the reader's
	 * preferences. `language:unknown` is used instead when no language was
	 * ever proven.
	 */
	public static function language(string $tag): string
	{
		return self::LANGUAGE_PREFIX . $tag;
	}

	/**
	 * A consented behavioral signal of this kind touched the candidate.
	 */
	public static function signal(RecommendationSignalKind $kind): string
	{
		return self::SIGNAL_PREFIX . $kind->value;
	}

	/**
	 * The diversification pass held this item back at least once for the
	 * given dimension (`author`, `domain`, `protocol` or `topic`).
	 */
	public static function diversity(string $dimension): string
	{
		if (!in_array($dimension, ['author', 'domain', 'protocol', 'topic'], true)) {
			throw new InvalidArgumentException('Unknown recommendation diversity dimension: ' . $dimension);
		}

		return self::DIVERSITY_PREFIX . $dimension;
	}
}
