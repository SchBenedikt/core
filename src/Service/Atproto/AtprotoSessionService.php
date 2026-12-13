<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoOAuthSession;
use AlohaSocial\Core\Domain\Atproto\AtprotoSessionRefreshException;
use AlohaSocial\Core\Domain\Atproto\AtprotoSessionRefresher;
use AlohaSocial\Core\Domain\Atproto\AtprotoSessionStore;
use AlohaSocial\Core\Platform\Clock\Clock;

/**
 * Returns a usable session and rotates it before expiry.
 *
 * The service intentionally has no account-linking or token-format logic. A
 * host resolves its local user id to a stored OAuth session, and this service
 * refreshes and persists the rotated token pair through the host's store.
 */
final class AtprotoSessionService
{
	public const REFRESH_LEEWAY_SECONDS = 60;

	public function __construct(
		private readonly AtprotoSessionStore $sessions,
		private readonly AtprotoSessionRefresher $refresher,
		private readonly Clock $clock,
	) {
	}

	/**
	 * @throws AtprotoSessionRefreshException when an expired session cannot be refreshed
	 */
	public function current(string $localUserId): ?AtprotoOAuthSession
	{
		$session = $this->sessions->find($localUserId);
		if ($session === null) {
			return null;
		}

		if (!$session->needsRefresh($this->clock->now(), self::REFRESH_LEEWAY_SECONDS)) {
			return $session;
		}

		$rotated = $this->refresher->refresh($session);
		if ($rotated->did !== $session->did) {
			throw AtprotoSessionRefreshException::invalidResponse('the refreshed session changed the DID');
		}

		// A concurrent worker may have rotated the same expiring session
		// while this refresh was in flight. Its token pair is now the stored
		// one; overwriting it with ours would strand both workers on a
		// consumed refresh token. Re-read and keep the winner.
		if (!$this->sessions->saveIfUnchanged($localUserId, $session, $rotated)) {
			$stored = $this->sessions->find($localUserId);
			if ($stored !== null && $stored->did === $session->did && !$stored->needsRefresh($this->clock->now(), self::REFRESH_LEEWAY_SECONDS)) {
				return $stored;
			}

			// The store changed under us and offers no usable session. Fall
			// back to a plain save so the caller still gets a working session
			// instead of a failure caused by a lost race.
			$this->sessions->save($localUserId, $rotated);
		}

		return $rotated;
	}
}
