<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * The durable state of one PDS account migration.
 *
 * `AwaitingConfirmation` means the checkpoint exists but no side effect has
 * run yet; the user must confirm explicitly before provisioning or export.
 * `Failed` keeps the step and checkpoint so `resume` retries the same step
 * instead of starting over. `Cancelled` and `Completed` are terminal.
 */
enum PdsMigrationState: string
{
	case AwaitingConfirmation = 'awaiting_confirmation';
	case InProgress = 'in_progress';
	case Completed = 'completed';
	case Failed = 'failed';
	case Cancelled = 'cancelled';
}
