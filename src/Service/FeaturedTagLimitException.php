<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

/**
 * An account reached the featured-hashtag limit.
 *
 * The limit keeps the profile read one bounded query. It is a client error:
 * the caller has to unfeature a tag before adding another one.
 */
final class FeaturedTagLimitException extends \RuntimeException
{
	public function __construct(public readonly int $limit)
	{
		parent::__construct(
			'An account can feature at most ' . $limit . ' hashtags.',
		);
	}
}
