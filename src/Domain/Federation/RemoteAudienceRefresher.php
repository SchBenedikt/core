<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Optional companion capability of {@see RemotePostImporter}.
 *
 * Remote rows cached before the audience column existed carry `audience =
 * NULL`, which every read rule treats as followers-only out of caution. When
 * the origin can prove the object's real audience, the host refreshes the
 * stored row once so a legitimate interaction on verified-public content is
 * not refused forever. Implementations must leave the row untouched when the
 * origin cannot prove an audience — the fail-closed gate stays in place.
 */
interface RemoteAudienceRefresher
{
	/**
	 * Re-reads the object's audience from its origin and upgrades a stored
	 * `NULL` audience when the origin proves `public` or `unlisted`. Any
	 * other outcome — private object, unreachable origin, already-known
	 * audience — leaves the store unchanged. Never throws for a routine
	 * refusal; transport failures are swallowed like a cache miss.
	 */
	public function refreshAudience(string $objectId): void;
}
