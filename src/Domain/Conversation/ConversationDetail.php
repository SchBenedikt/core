<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Conversation;

use AlohaSocial\Core\Domain\Post\Post;

/**
 * One conversation with a page of its messages, newest first.
 *
 * Only messages the account may read are listed; `cursorPost` continues
 * the message page and is null on the last page.
 */
final readonly class ConversationDetail
{
	/**
	 * @param list<Post> $messages
	 */
	public function __construct(
		public Conversation $conversation,
		public array $messages,
		public ?Post $cursorPost,
		public bool $hasMore,
	) {
	}
}
