<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use RuntimeException;

/**
 * The grant an authorization URL names does not exist, or the post it covers
 * is gone, private or no longer admits the replier.
 */
final class ReplyAuthorizationNotFoundException extends RuntimeException
{
	public function __construct(string $grantId)
	{
		parent::__construct('No reply authorization exists for "' . $grantId . '".');
	}
}
