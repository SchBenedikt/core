<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

/**
 * The host-owned account rows a cutover export needs.
 *
 * Accounts are never core-owned (ADR 0006): the standalone host
 * projects its account table, the Nextcloud bridge projects NC
 * users — both through this one seam, so {@see CutoverRunner}
 * stays host-neutral. Rows carry the export identity mapping
 * (legacy id -> local user id, actor URL, signing key id); the
 * core never sees credentials.
 */
interface CutoverAccountSource
{
	/**
	 * @return list<array{legacy_user_id: string, local_user_id: string, actor_url: string, key_id: string}>
	 */
	public function accountRows(): array;

	/**
	 * Local user ids the export enumerates per-account sections
	 * for, in the same spirit as {@see accountRows()} (usually
	 * derived from it).
	 *
	 * @return list<string>
	 */
	public function localUserIds(): array;
}
