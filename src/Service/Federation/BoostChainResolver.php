<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;

/**
 * Resolves the object a boost chain ultimately amplifies.
 *
 * A remote Announce is stored keyed by the object it names. When that
 * object is itself an Announce this instance already imported, the named
 * id is the earlier boost's activity id — not a post. Following the stored
 * boost row lands on the canonical object every hop amplifies, so boost
 * counts, delete pairing and interaction events never split across chain
 * hops. The walk is bounded and stops at the first id that is not a live
 * boost row; a cycle or an over-long chain simply keeps the last id.
 */
final class BoostChainResolver
{
	private const MAX_DEPTH = 8;

	public function __construct(
		private readonly RemotePostRepository $posts,
	) {
	}

	public function resolve(string $objectId): string
	{
		for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
			$row = $this->posts->findByActivityId($objectId);
			if ($row === null || $row->kind !== RemotePostKind::Boost || $row->deletedAt !== null) {
				return $objectId;
			}

			$objectId = $row->objectId;
		}

		return $objectId;
	}
}
