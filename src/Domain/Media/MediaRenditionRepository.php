<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

/**
 * Storage of processed-video rendition metadata.
 *
 * Rendition bytes live in the same `BlobStore` as the attachment they derive
 * from; this repository only owns the rows that make a rung addressable.
 * Rows are written only after their blob succeeded, and removed together
 * with the attachment they belong to.
 */
interface MediaRenditionRepository
{
	public function insert(MediaRendition $rendition): void;

	/**
	 * All rungs of one attachment, lowest ordinal first.
	 *
	 * @return list<MediaRendition>
	 */
	public function forAttachment(string $attachmentId): array;

	public function find(string $attachmentId, int $ordinal): ?MediaRendition;

	/**
	 * Removes every rung row of one attachment. The caller deletes the blobs;
	 * this only drops the metadata. Returns the removed rows so the caller
	 * knows which storage keys to clean.
	 *
	 * @return list<MediaRendition>
	 */
	public function deleteForAttachment(string $attachmentId): array;
}
