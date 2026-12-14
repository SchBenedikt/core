<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * One indexed blob reference: a blob CID referenced by a representative
 * record (the smallest record URI for that CID, matching the ordering
 * listMissingBlobs has always reported).
 */
final readonly class PdsBlobReference
{
	public function __construct(
		public string $cid,
		public string $recordUri,
	) {
	}
}
