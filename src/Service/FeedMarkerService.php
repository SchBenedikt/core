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
 */
final class FeedMarkerService
{
	private const FEED_PATTERN = '/^[a-z0-9][a-z0-9:._-]{0,62}$/';

	public function __construct(
		private readonly FeedMarkerRepository $markers,
		private readonly Clock $clock,
	) {
	}

	public function marker(string $userId, string $feed): ?FeedMarker
	{
		$this->assertFeed($feed);

		return $this->markers->find($userId, $feed);
	}

	public function advance(string $userId, string $feed, string $anchorPostId, DateTimeImmutable $anchorAt): FeedMarker
	{
		$this->assertFeed($feed);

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
	}

	public function reset(string $userId, string $feed): void
	{
		$this->assertFeed($feed);

		$this->markers->clear($userId, $feed);
	}

	private function assertFeed(string $feed): void
	{
		if (preg_match(self::FEED_PATTERN, $feed) !== 1) {
			throw new InvalidArgumentException('Unknown feed marker name.');
		}
	}
}
