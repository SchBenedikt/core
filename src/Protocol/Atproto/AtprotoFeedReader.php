<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedGenerator;

/**
 * Reads custom `app.bsky.feed.generator` feeds through an AppView.
 *
 * This is a read port, not a feed store: the account supplies the PDS and
 * token, and the AppView stays the authority for which posts a generator
 * selects. Callers pass the generator's AT URI; `cursor` is opaque and must
 * be returned unchanged to page forward.
 */
interface AtprotoFeedReader
{
	/**
	 * Resolves one generator record (`app.bsky.feed.getFeedGenerator`).
	 *
	 * @throws AtprotoFeedException GENERATOR_UNAVAILABLE when the AppView does not know the feed,
	 *                                UNAVAILABLE when it cannot be reached, INVALID_RESPONSE on garbage
	 */
	public function getFeedGenerator(
		AtprotoAccount $account,
		string $feedUri,
	): AtprotoFeedGenerator;

	/**
	 * One page of a generator's posts (`app.bsky.feed.getFeed`).
	 *
	 * @throws AtprotoFeedException as getFeedGenerator()
	 */
	public function getFeed(
		AtprotoAccount $account,
		string $feedUri,
		int $limit = AtprotoTimelineReader::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoTimelinePage;

	/**
	 * The feeds the AppView suggests to this viewer
	 * (`app.bsky.unspecced.getSuggestedFeeds`). Feeds that are not generator
	 * records are skipped; the AppView decides the suggestions.
	 *
	 * @return list<AtprotoFeedGenerator>
	 *
	 * @throws AtprotoFeedException as getFeedGenerator()
	 */
	public function getSuggestedFeeds(
		AtprotoAccount $account,
		int $limit = self::SUGGESTED_LIMIT,
	): array;

	public const SUGGESTED_LIMIT = 50;
}
