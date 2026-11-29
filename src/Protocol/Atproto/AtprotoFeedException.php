<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use RuntimeException;

/**
 * An AppView feed read could not be completed.
 *
 * `reason` is stable: `feed_unavailable` means the AppView could not be
 * reached or refused the request, `feed_generator_unavailable` means the
 * named generator does not exist there, and `feed_invalid_response` means
 * the answer could not be parsed. A host maps them to distinct errors
 * instead of showing an empty feed for a failed request.
 */
final class AtprotoFeedException extends RuntimeException
{
	public const UNAVAILABLE = 'feed_unavailable';

	public const INVALID_RESPONSE = 'feed_invalid_response';

	public const GENERATOR_UNAVAILABLE = 'feed_generator_unavailable';

	public function __construct(
		public readonly string $reason,
		string $message,
	) {
		parent::__construct($message);
	}
}
