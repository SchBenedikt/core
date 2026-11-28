<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Where one queued delivery of a local post currently stands.
 *
 * The queue itself forgets a job the moment it completes, so the durable
 * record of "did the peer get it" has to live beside it. The states mirror
 * what an author can act on: waiting for its first or next attempt, in
 * flight right now, failed and awaiting a retry, delivered, or given up.
 */
enum PostDeliveryState: string
{
	case Waiting = 'waiting';
	case Sending = 'sending';
	case Failing = 'failing';
	case Delivered = 'delivered';
	case Abandoned = 'abandoned';
}
