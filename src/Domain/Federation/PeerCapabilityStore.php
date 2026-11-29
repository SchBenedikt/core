<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * The bounded cache of peer NodeInfo answers.
 *
 * Reads never fetch: the publish path may only look a host up here, and a
 * miss or a stale row means "use the configured default", not "go ask the
 * peer". Refreshing is an explicit operation a host schedules off the hot
 * path. The store is bounded twice — entries older than
 * {@see self::TTL_SECONDS} are useless to a reader and entries beyond
 * {@see self::MAX_ENTRIES} are evicted oldest-first — so a peer cannot fill
 * it without limit.
 */
interface PeerCapabilityStore
{
	/** How long a NodeInfo answer stays fresh enough to trust. */
	public const TTL_SECONDS = 604_800;

	/** The hard row cap, oldest `checked_at` evicted first. */
	public const MAX_ENTRIES = 256;

	/**
	 * The stored capability for a host in {@see PeerCapability::normalizeHost()}
	 * form, fresh or stale — freshness is the reader's call so both adapters
	 * stay interchangeable.
	 */
	public function find(string $host): ?PeerCapability;

	/**
	 * Stores or replaces the capability for its host and evicts expired and
	 * over-cap entries.
	 */
	public function put(PeerCapability $capability): void;
}
