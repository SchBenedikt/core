<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * The bounded cache of peer-reported engagement totals.
 *
 * Reads never fetch: the status read path may only look an object up here,
 * and a miss or a stale row means "no peer-reported total", not "go ask the
 * peer". Refreshing is an explicit operation a host schedules off the hot
 * path. The store is bounded twice — entries older than
 * {@see self::TTL_SECONDS} are useless to a reader and entries beyond
 * {@see self::MAX_ENTRIES} are evicted oldest-first — so remote objects
 * cannot fill it without limit.
 */
interface RemoteEngagementTotalsStore
{
	/** How long a reported total stays fresh enough to show as current. */
	public const TTL_SECONDS = 3600;

	/** The hard row cap, oldest `fetched_at` evicted first. */
	public const MAX_ENTRIES = 2048;

	/**
	 * The stored totals for a remote object id, fresh or stale — freshness
	 * is the reader's call so both adapters stay interchangeable.
	 */
	public function find(string $objectId): ?RemoteEngagementTotals;

	/**
	 * The stored totals for several object ids in one read, keyed by object
	 * id; ids with no row are absent from the result.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, RemoteEngagementTotals>
	 */
	public function findMany(array $objectIds): array;

	/**
	 * Stores or replaces the totals for their object id and evicts expired
	 * and over-cap entries.
	 */
	public function put(RemoteEngagementTotals $totals): void;
}
