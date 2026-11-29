<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Timeline\FeedMarker;
use AlohaSocial\Core\Domain\Timeline\FeedMarkerRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use DateTimeImmutable;
use InvalidArgumentException;

use function preg_match;

/**
 * Read anchors for named feeds.
 *
 * A feed name is an opaque lowercase token the host chooses (`home`,
 * `public`, `tag:rust`, …); the core only bounds its shape so a marker row
 * can never be keyed by arbitrary input. Anchors move forward only — the
 * repository enforces monotonicity so concurrent devices cannot rewind a
 * read position — and `reset` is the explicit way back to "everything is
 * new".
 *
 * An account keeps at most {@see MAX_FEEDS_PER_USER} distinct feed markers;
 * advancing a new feed past the cap is refused while existing feeds stay
 * writable. When the post an anchor points at is deleted the marker recovers
 * with reset semantics — the row is cleared so the feed is unread again
 * rather than pointing at nothing — but only for anchors the core can prove
 * were deleted; ids it never stored (notification ids, filtered-out posts)
 * are kept.
 */
final class FeedMarkerService
{
	private const FEED_PATTERN = '/^[a-z0-9][a-z0-9:._-]{0,62}$/';

	/**
	 * Distinct feed markers one account may keep. Real clients use a handful
	 * of feeds (`home`, `public`, `notifications`, a few tags); the cap only
	 * stops unbounded marker storage.
	 */
	public const MAX_FEEDS_PER_USER = 16;

	public function __construct(
		private readonly FeedMarkerRepository $markers,
		private readonly Clock $clock,
		private readonly ?FeedAnchorProbe $anchors = null,
		private readonly ?TransactionRunner $transactions = null,
	) {
	}

	public function marker(string $userId, string $feed): ?FeedMarker
	{
		$this->assertFeed($feed);

		$marker = $this->markers->find($userId, $feed);
		if ($marker !== null && $this->anchorDeleted($marker)) {
			$this->markers->clear($userId, $feed);

			return null;
		}

		return $marker;
	}

	/**
	 * The marker a timeline page can expose as its read boundary.
	 *
	 * Unlike {@see marker()} an unusable feed name yields null instead of an
	 * exception: handlers derive the feed name from the route and a name
	 * outside the marker alphabet simply has no boundary.
	 */
	public function boundary(string $userId, string $feed): ?FeedMarker
	{
		try {
			return $this->marker($userId, $feed);
		} catch (InvalidArgumentException) {
			return null;
		}
	}

	public function advance(string $userId, string $feed, string $anchorPostId, DateTimeImmutable $anchorAt): FeedMarker
	{
		$this->assertFeed($feed);

		$work = function () use ($userId, $feed, $anchorPostId, $anchorAt): FeedMarker {
			$existing = $this->markers->find($userId, $feed);
			if ($existing === null && $this->markers->countForUser($userId) >= self::MAX_FEEDS_PER_USER) {
				throw new FeedMarkerLimitException(self::MAX_FEEDS_PER_USER);
			}

			// A marker whose anchor was deleted must not pin the feed at a
			// dead position: clearing it first lets the new anchor win even
			// when its timestamp is older than the corpse's.
			if ($existing !== null && $this->anchorDeleted($existing)) {
				$this->markers->clear($userId, $feed);
			}

			$marker = new FeedMarker(
				id: FeedMarker::idFor($userId, $feed),
				userId: $userId,
				feed: $feed,
				anchorPostId: $anchorPostId,
				anchorAt: $anchorAt,
				updatedAt: $this->clock->now(),
			);
			$this->markers->save($marker);

			// The repository keeps the newer anchor; report what is actually stored
			// so a stale writer sees the winning position instead of its own.
			return $this->markers->find($userId, $feed) ?? $marker;
		};

		// The cap check and the insert must not interleave with a concurrent
		// writer, or two requests could both squeeze past the limit.
		return $this->transactions?->transaction($work) ?? $work();
	}

	public function reset(string $userId, string $feed): void
	{
		$this->assertFeed($feed);

		$this->markers->clear($userId, $feed);
	}

	private function anchorDeleted(FeedMarker $marker): bool
	{
		return $this->anchors?->isDeleted($marker->anchorPostId) === true;
	}

	private function assertFeed(string $feed): void
	{
		if (preg_match(self::FEED_PATTERN, $feed) !== 1) {
			throw new InvalidArgumentException('Unknown feed marker name.');
		}
	}
}
