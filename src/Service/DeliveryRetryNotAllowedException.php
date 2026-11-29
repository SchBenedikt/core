<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use RuntimeException;

/**
 * A dead-letter retry was requested for a delivery the account may not
 * retry, or whose logical work is no longer retryable.
 *
 * The handler maps this to a conflict, never to a silent no-op, so the
 * caller learns why nothing was requeued.
 */
final class DeliveryRetryNotAllowedException extends RuntimeException
{
}
