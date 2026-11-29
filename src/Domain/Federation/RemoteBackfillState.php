<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * The durable state of one actor's outbox backfill.
 *
 * `running` means a queued job owns the cursor and will continue it;
 * `completed` means the outbox had no `next` page; `failed` means a permanent
 * refusal (unfollowed actor, unusable document, out-of-scope pagination)
 * stopped the run. A failed or completed row keeps its cursor so an operator
 * can see where it stopped; scheduling again starts a fresh run.
 */
enum RemoteBackfillState: string
{
	case Running = 'running';
	case Completed = 'completed';
	case Failed = 'failed';
}
