<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Jobs\RetryAfterAware;
use RuntimeException;

/**
 * A peer answered a delivery with a retryable failure.
 *
 * Transport errors, 408, 429 and 5xx all land here: the queue retries with
 * backoff. When the peer sent `Retry-After`, the delay travels on the
 * exception so the queue can honour it instead of guessing.
 */
final class DeliveryFailedException extends RuntimeException implements RetryAfterAware
{
	public function __construct(
		public readonly string $inbox,
		public readonly int $status,
		private readonly int $retryAfterSeconds = 0,
	) {
		parent::__construct('Delivery to ' . $inbox . ' failed with HTTP ' . $status . '.');
	}

	public function retryAfterSeconds(): int
	{
		return $this->retryAfterSeconds;
	}
}
