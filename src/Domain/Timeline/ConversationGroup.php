<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use InvalidArgumentException;

/**
 * One conversation inside a grouped feed page.
 *
 * The anchor entry (a root post when it is on the page, otherwise the newest
 * visible reply) stays a regular timeline row; this object carries the rest
 * of the verified conversation: the canonical parent context, the distinct
 * participants and the bounded set of member replies. `collapsedCount`
 * reports how many members were left out so the client can offer to expand
 * through the ordinary reply/thread routes instead of this payload.
 */
final readonly class ConversationGroup
{
	/**
	 * How many member replies a grouped card carries inline. Longer chains
	 * collapse into `collapsedCount`; the feed never renders an unbounded
	 * thread.
	 */
	public const MAX_REPLIES = 5;

	/**
	 * @param list<TimelineEntry> $members member replies, newest first
	 * @param list<string>        $participants distinct author ids, first seen first
	 */
	public function __construct(
		public string $rootRef,
		public bool $rootVerified,
		public ?ConversationContext $root,
		public array $members,
		public array $participants,
		public int $collapsedCount,
	) {
		if ($rootRef === '') {
			throw new InvalidArgumentException('A conversation group needs a root ref.');
		}

		if ($collapsedCount < 0) {
			throw new InvalidArgumentException('A collapsed count cannot be negative.');
		}
	}

	/**
	 * @param list<array<string, mixed>> $replyRows already-presented member rows
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(array $replyRows): array
	{
		return [
			'root_ref' => $this->rootRef,
			'root_verified' => $this->rootVerified,
			'root' => $this->root?->toArray(),
			'participants' => $this->participants,
			'replies' => $replyRows,
			'collapsed_count' => $this->collapsedCount,
		];
	}
}
