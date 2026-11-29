<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use InvalidArgumentException;

use function mb_strlen;

/**
 * A verified remote-follow intent target, ready for a signed-in confirmation.
 *
 * This is deliberately only a description: opening a FEP-3b86 follow link
 * must never follow anyone by itself. The values let a host render a
 * confirmation page; the follow itself still goes through the ordinary
 * authenticated follow API once the person confirms.
 */
final readonly class RemoteFollowIntent
{
	public function __construct(
		/** The canonical actor id the confirmation would follow. */
		public string $actorId,
		/** The remote display name when the lookup carried one. */
		public ?string $displayName = null,
		/** The `user@host` handle when the intent named one. */
		public ?string $handle = null,
		/** A validated post-confirmation redirect, or null for the default. */
		public ?string $nextUrl = null,
	) {
		if ($actorId === '' || mb_strlen($actorId) > RemoteActor::MAX_URL_LENGTH) {
			throw new InvalidArgumentException('A follow intent needs a bounded actor id.');
		}
	}
}
