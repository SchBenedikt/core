<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Conversation;

use AlohaSocial\Core\Domain\Post\Post;

/**
 * One direct-message thread as the signed-in account sees it.
 *
 * The id is the thread root's post id, so it stays stable while replies
 * arrive. `lastMessage` is the newest message visible to the account;
 * `participants` lists every other party of the thread — authors and
 * explicit recipients of its messages, never accounts merely mentioned.
 */
final readonly class Conversation
{
	/**
	 * @param list<string> $participants actor ids other than the viewer, sorted
	 */
	public function __construct(
		public string $id,
		public Post $lastMessage,
		public bool $unread,
		public bool $dismissed,
		public bool $muted,
		public array $participants,
	) {
	}
}
