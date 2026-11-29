<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Conversation;

use AlohaSocial\Core\Domain\Post\Post;

/**
 * One page of an account's conversations, newest message first.
 *
 * Paging is by message, not by conversation: `cursorPost` is the newest
 * message of the last collected thread, so a thread with messages on both
 * sides of the cursor can appear on two pages. A client keys on the
 * conversation id and updates the row rather than duplicating it.
 */
final readonly class ConversationPage
{
	/**
	 * @param list<Conversation> $conversations
	 */
	public function __construct(
		public array $conversations,
		public ?Post $cursorPost,
		public bool $hasMore,
	) {
	}
}
