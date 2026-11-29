<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * What a viewer does with content carrying an effective label.
 *
 * `hide` removes the item from the projection, `warn` keeps it visible but
 * marked, and `ignore` treats the label as informational only. Ordering is
 * the severity order used when several labels disagree: the strictest
 * action wins.
 */
enum AtprotoLabelAction: string
{
	case Hide = 'hide';

	case Warn = 'warn';

	case Ignore = 'ignore';

	public function severity(): int
	{
		return match ($this) {
			self::Hide => 3,
			self::Warn => 2,
			self::Ignore => 1,
		};
	}

	public static function strictest(self $a, self $b): self
	{
		return $a->severity() >= $b->severity() ? $a : $b;
	}
}
