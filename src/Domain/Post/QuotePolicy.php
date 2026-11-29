<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

/**
 * Host-provided decision whether a local account may quote another local
 * account's post.
 *
 * Quoting a remote post is governed by that author's own authorization
 * machinery; this policy only covers local targets, where the quoted author's
 * host preference is knowable.
 */
interface QuotePolicy
{
	public function allows(string $quoterId, string $quotedAuthorId): bool;
}
