<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;

/**
 * Searches posts and actors through an AppView.
 *
 * This is a read port, not a second post store: the account supplies the PDS
 * and token, and the AppView stays the authority for what matches a query.
 * Callers pass the query text; `cursor` is opaque and must be returned
 * unchanged to page forward.
 */
interface AtprotoSearchReader
{
	/**
	 * Post search (`app.bsky.feed.searchPosts`). `sort` is the AppView's own
	 * ranking switch (`top` or `latest`); anything else is rejected by the
	 * adapter before it reaches the wire.
	 *
	 * @throws AtprotoSearchException when the AppView refuses, is unreachable or answers unusably
	 */
	public function searchPosts(
		AtprotoAccount $account,
		string $query,
		int $limit = self::DEFAULT_LIMIT,
		?string $cursor = null,
		string $sort = self::SORT_TOP,
	): AtprotoTimelinePage;

	/**
	 * Actor search (`app.bsky.actor.searchActors`).
	 *
	 * @throws AtprotoSearchException as searchPosts()
	 */
	public function searchActors(
		AtprotoAccount $account,
		string $query,
		int $limit = self::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoActorSearchPage;

	public const DEFAULT_LIMIT = 30;

	public const SORT_TOP = 'top';

	public const SORT_LATEST = 'latest';
}
