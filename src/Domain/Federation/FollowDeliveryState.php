<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Where the transport of one outgoing Follow currently stands.
 *
 * This is deliberately separate from {@see FollowState}: the relationship
 * state answers "did the remote actor accept", the delivery state answers
 * "did our Follow activity reach its inbox". A follow can be delivered and
 * still await a remote decision, or terminally undelivered while the edge
 * stays pending. The values mirror the post-delivery lifecycle so both
 * diagnostics read the same way.
 */
enum FollowDeliveryState: string
{
	case Waiting = 'waiting';
	case Sending = 'sending';
	case Failing = 'failing';
	case Delivered = 'delivered';
	case Abandoned = 'abandoned';
}
