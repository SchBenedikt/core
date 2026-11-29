<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;
use InvalidArgumentException;

use function is_int;
use function mb_strlen;
use function trim;

/**
 * The engagement totals one remote peer last reported for one object.
 *
 * This is deliberately *reported*, never observed: the numbers come from the
 * origin's own collection metadata (`totalItems`), fetched off the read path
 * by an explicit refresh and cached with a TTL. A null count means the peer
 * did not say — unknown is not zero. The row's age is part of the value, so
 * readers can mark a stale answer instead of presenting it as current.
 */
final readonly class RemoteEngagementTotals
{
	/**
	 * Upper bound for a single reported count. Peer documents are untrusted
	 * input; a total beyond this is treated as malformed, never stored.
	 */
	public const MAX_COUNT = 1_000_000_000_000;

	public string $objectId;

	public function __construct(
		string $objectId,
		public ?int $likes,
		public ?int $boosts,
		public DateTimeImmutable $fetchedAt,
	) {
		$objectId = trim($objectId);
		if ($objectId === '' || mb_strlen($objectId) > RemotePost::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('Remote engagement totals need a bounded object id.');
		}

		$this->objectId = $objectId;

		foreach (['likes' => $likes, 'boosts' => $boosts] as $field => $count) {
			if ($count !== null && (!is_int($count) || $count < 0 || $count > self::MAX_COUNT)) {
				throw new InvalidArgumentException('A reported engagement count is out of range: ' . $field . '.');
			}
		}
	}

	/**
	 * Whether the answer is older than the store's freshness window. The
	 * store may still return the row; staleness is the reader's call, exactly
	 * like the peer-capability cache.
	 */
	public function isStale(DateTimeImmutable $now): bool
	{
		return $now->getTimestamp() - $this->fetchedAt->getTimestamp()
			> RemoteEngagementTotalsStore::TTL_SECONDS;
	}
}
