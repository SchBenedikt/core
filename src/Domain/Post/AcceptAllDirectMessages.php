<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

/**
 * The default policy: every local account may message every other local
 * account.
 *
 * A host that exposes a direct-message audience preference supplies its own
 * policy instead.
 */
final class AcceptAllDirectMessages implements DirectMessagePolicy
{
	public function allows(string $senderId, string $recipientId): bool
	{
		return true;
	}
}
