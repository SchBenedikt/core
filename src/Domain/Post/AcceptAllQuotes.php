<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

/**
 * The default policy: every local account may quote every other local
 * account's quotable post.
 *
 * A host that exposes a quote-audience preference supplies its own policy
 * instead.
 */
final class AcceptAllQuotes implements QuotePolicy
{
	public function allows(string $quoterId, string $quotedAuthorId): bool
	{
		return true;
	}
}
