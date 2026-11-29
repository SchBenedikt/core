<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use RuntimeException;

/**
 * A retry was requested for a follow edge whose delivery cannot be retried.
 *
 * The edge exists but its relationship or transport state does not allow a
 * new attempt: it is already accepted or rejected, a delivery is still in
 * flight or retrying on its own, or the Follow already reached the remote
 * inbox and only awaits the peer's decision. The handler maps this to a
 * conflict, never to a silent no-op, so the caller learns why nothing was
 * queued.
 */
final class FollowRetryNotAllowedException extends RuntimeException
{
}
