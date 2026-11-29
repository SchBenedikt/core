<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

/**
 * A bounded remote response body, its normalized content type and the
 * validators a later conditional request can reuse.
 *
 * `notModified` marks a `304` answer to a conditional fetch: the body is
 * empty and the caller keeps the copy it already stored.
 */
final readonly class RemoteFetchResult
{
	public function __construct(
		public string $body,
		public ?string $contentType = null,
		public ?string $etag = null,
		public ?string $lastModified = null,
		public bool $notModified = false,
	) {
	}
}
