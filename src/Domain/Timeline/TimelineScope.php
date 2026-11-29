<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

/**
 * Which stored posts a public surface may enumerate.
 *
 * `Local` is the historical behaviour: only this instance's own posts.
 * `Federated` adds the remote posts this instance already imported — the
 * "federated-known" scope: no peer is ever contacted while a timeline is
 * read, so a remote row can only appear after federation delivered it.
 * `All` merges both stores into one timeline.
 *
 * Remote rows stay fail-closed in every scope: only stored `public` posts
 * qualify, and the reader's blocks, mutes, moderation and domain hides
 * apply before a row is shown.
 */
enum TimelineScope: string
{
	case Local = 'local';

	case Federated = 'federated';

	case All = 'all';

	/**
	 * The scope a `scope` query value names, or null when it names none.
	 */
	public static function parse(?string $value): ?self
	{
		return $value === null ? null : self::tryFrom($value);
	}
}
