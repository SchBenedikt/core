<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use RuntimeException;

/**
 * An AppView search could not be completed.
 *
 * `reason` is stable: a host maps `search_unavailable` to a temporary
 * failure and `search_invalid_response` to a protocol error, instead of
 * showing an empty result set for a failed request.
 */
final class AtprotoSearchException extends RuntimeException
{
	public const UNAVAILABLE = 'search_unavailable';

	public const INVALID_RESPONSE = 'search_invalid_response';

	public function __construct(
		public readonly string $reason,
		string $message,
	) {
		parent::__construct($message);
	}
}
