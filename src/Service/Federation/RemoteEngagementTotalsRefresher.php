<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotals;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\Clock;
use JsonException;

use function is_array;
use function is_int;
use function is_string;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Refreshes one remote post's peer-reported engagement totals.
 *
 * This is the only place that asks a peer for its like/share totals, and it
 * is never on the read path: a host schedules it (cron, worker, or after an
 * inbox interaction) and status reads only ever look the answer up in the
 * bounded store. The fetch goes to the object's own URL — the same address
 * the origin gave us — through the SSRF-guarded fetcher, so a stored object
 * id can never turn into a request to an internal address.
 *
 * Only objects whose audience lets an anonymous fetch answer are refreshed:
 * boosts carry no totals of their own, and followers-only or direct posts
 * would fail authorization at the origin anyway. A fetch or parse failure
 * stores nothing, so the next scheduled pass may try again; a successful
 * answer is stored even when it reports no totals, which records "checked,
 * the peer reports nothing" for the TTL instead of re-asking.
 */
final class RemoteEngagementTotalsRefresher
{
	private const TIMEOUT_SECONDS = 5;

	private const MAX_BYTES = 262_144;

	private const MAX_REDIRECTS = 2;

	private const ACCEPT = 'application/activity+json, application/ld+json';

	public function __construct(
		private readonly RemoteEngagementTotalsStore $totals,
		private readonly RemoteFetcher $fetcher,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Fetches the object's own document and stores the reported totals.
	 * Returns false when nothing was learned — a refused object kind or
	 * audience, or a fetch/parse failure that left no row behind.
	 */
	public function refresh(RemotePost $post): bool
	{
		if ($post->kind !== RemotePostKind::Post) {
			return false;
		}

		if ($post->audience !== Visibility::Public && $post->audience !== Visibility::Unlisted) {
			return false;
		}

		try {
			$body = $this->fetcher->fetch(
				$post->objectId,
				self::ACCEPT,
				self::TIMEOUT_SECONDS,
				self::MAX_BYTES,
				self::MAX_REDIRECTS,
			)->body;
			$document = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
		} catch (RemoteFetchException | JsonException) {
			return false;
		}

		if (!is_array($document)) {
			return false;
		}

		// The fetched document must be the object that was asked for: a
		// redirect (or a confused peer) serving a different object must
		// not attribute that object's totals to this post.
		$documentId = $document['id'] ?? null;
		if (!is_string($documentId) || trim($documentId) !== trim($post->objectId)) {
			return false;
		}

		$likes = $this->total($document, 'like');
		$boosts = $this->total($document, 'shares');

		try {
			$this->totals->put(new RemoteEngagementTotals(
				objectId: $post->objectId,
				likes: $likes,
				boosts: $boosts,
				fetchedAt: $this->clock->now(),
			));
		} catch (\InvalidArgumentException) {
			// A reported total outside the bound is malformed peer data; the
			// object simply has no cached answer until the next refresh.
			return false;
		}

		return true;
	}

	/**
	 * The `totalItems` of one collection property (`like`, `shares`), or null
	 * when the peer did not report a bounded non-negative integer.
	 *
	 * @param array<string, mixed> $document
	 */
	private function total(array $document, string $property): ?int
	{
		$collection = $document[$property] ?? null;
		if (!is_array($collection)) {
			return null;
		}

		$total = $collection['totalItems'] ?? null;
		if (!is_int($total) || $total < 0 || $total > RemoteEngagementTotals::MAX_COUNT) {
			return null;
		}

		return $total;
	}
}
