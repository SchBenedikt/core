<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use RuntimeException;

/**
 * A refused local poll vote with a stable reason.
 *
 * The reason (`validation_failed`, `poll_ended`, `already_voted`,
 * `polls_not_configured`) is part of the contract: the Mastodon
 * compatibility handler forwards it verbatim and the neutral handler
 * maps it to its field-error shape. Do not rename reasons casually.
 */
final class PollVoteException extends RuntimeException
{
	public function __construct(
		public readonly string $reason,
		string $message,
		public readonly int $status = 422,
	) {
		parent::__construct($message);
	}
}
