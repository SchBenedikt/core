<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Where one queued delivery of a remote interaction currently stands.
 *
 * The values mirror {@see PostDeliveryState} plus `dropped`: an interaction
 * job can be abandoned by policy at dispatch — the account blocked the
 * actor after the job was queued — which is a deliberate outcome, not a
 * failure, so it gets its own terminal state instead of `abandoned`.
 */
enum InteractionDeliveryState: string
{
	case Waiting = 'waiting';
	case Sending = 'sending';
	case Failing = 'failing';
	case Delivered = 'delivered';
	case Abandoned = 'abandoned';
	case Dropped = 'dropped';
}
