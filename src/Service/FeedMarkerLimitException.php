<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use InvalidArgumentException;

/**
 * An account tried to keep a marker for more distinct feeds than allowed.
 *
 * The cap bounds marker storage per account; it is a client error — the
 * caller resets an unused feed before adding another one.
 */
final class FeedMarkerLimitException extends InvalidArgumentException
{
	public function __construct(public readonly int $limit)
	{
		parent::__construct(
			'An account can keep read markers for at most ' . $limit . ' feeds.',
		);
	}
}
