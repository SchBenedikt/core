<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Jobs\JobFailureCode;
use AlohaSocial\Core\Jobs\TerminalJobException;
use RuntimeException;

/**
 * A peer permanently refused a delivery.
 *
 * A 3xx or a 4xx other than 408/429 cannot be fixed by sending the same
 * signed activity again: the inbox moved, the actor is gone or the peer
 * rejects the activity itself. Retrying would only burn attempts, so the
 * job dead-letters at once with the status as its stable reason. An
 * operator can still requeue the logical work explicitly.
 */
final class DeliveryRejectedException extends RuntimeException implements TerminalJobException
{
	public function __construct(
		public readonly string $inbox,
		public readonly int $status,
	) {
		parent::__construct('Delivery to ' . $inbox . ' was rejected with HTTP ' . $status . '.');
	}

	public function errorCode(): string
	{
		return JobFailureCode::DELIVERY_REJECTED;
	}
}
