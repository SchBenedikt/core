<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use InvalidArgumentException;

use function strlen;
use function trim;

/**
 * One resolved profile link of a remote AT Protocol account.
 *
 * `uri` and `cid` identify the `app.bsky.actor.link` record the profile pins;
 * `url`, `title` and `iconCid` are its validated content. A link whose record
 * is missing, deleted or no longer matches the pinned CID is dropped by the
 * projection instead of being guessed.
 */
final readonly class AtprotoActorProfileLink
{
	public function __construct(
		public string $uri,
		public string $cid,
		public string $url,
		public ?string $title,
		public ?string $iconCid,
	) {
		if (!AtprotoIdentifiers::isAtUri($uri)) {
			throw new InvalidArgumentException('A profile link needs a valid AT URI.');
		}

		if ($cid === '' || trim($cid) !== $cid || strlen($cid) > AtprotoEvent::MAX_CID_LENGTH) {
			throw new InvalidArgumentException('A profile link needs a valid CID.');
		}
	}
}
