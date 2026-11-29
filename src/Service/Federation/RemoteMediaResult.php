<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

/**
 * The bytes and optional response content type of a fetched remote attachment,
 * plus the validators a later conditional request can reuse.
 *
 * `notModified` marks a `304` answer: the caller keeps the attachment it
 * already stored for the source URL.
 */
final readonly class RemoteMediaResult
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
