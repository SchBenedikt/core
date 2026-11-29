<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

/**
 * Host-provided decision whether a local account may send a direct post to
 * another local account.
 *
 * Direct posts are addressed by recipient id, so the policy is asked once per
 * recipient — including participants a direct reply inherits from its parent
 * conversation. The signature proves who is sending; this policy decides who
 * they may reach, so a refusal leaves no post and no notification.
 */
interface DirectMessagePolicy
{
	public function allows(string $senderId, string $recipientId): bool;
}
