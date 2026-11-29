<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

/**
 * The validators a remote source advertised the last time its bytes were
 * fetched, plus a fingerprint of those bytes.
 *
 * The attachment row is shared by every post that references the same source
 * URL, so the validators live beside it keyed by that URL: a later revision
 * can revalidate with `If-None-Match`/`If-Modified-Since`, and when a peer
 * serves new bytes under an unchanged URL the fingerprint proves the change
 * instead of guessing from headers alone.
 */
final readonly class RemoteMediaSource
{
	public function __construct(
		public ?string $etag = null,
		public ?string $lastModified = null,
		public ?string $fingerprint = null,
	) {
	}
}
