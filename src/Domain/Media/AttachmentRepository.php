<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use DateTimeImmutable;

/**
 * Storage of uploaded attachment metadata.
 *
 * Bytes live in a {@see \AlohaSocial\Core\Platform\Storage\BlobStore}; this
 * repository only owns the row that makes them addressable and auditable.
 */
interface AttachmentRepository
{
	/**
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the id is taken
	 */
	public function insert(Attachment $attachment): void;

	public function find(string $id): ?Attachment;

	/**
	 * Updates only the description. Unknown ids are a no-op; the caller has
	 * already loaded the row and validated ownership.
	 */
	public function updateAltText(string $id, ?string $altText): void;

	/**
	 * Updates only the focal point. Both coordinates travel together; null
	 * clears it. Unknown ids are a no-op.
	 */
	public function updateFocus(string $id, ?float $focusX, ?float $focusY): void;

	/**
	 * Persists one processing lifecycle transition. The caller has already
	 * validated the transition against {@see MediaProcessingState}; unknown
	 * ids are a no-op.
	 */
	public function updateProcessing(
		string $id,
		MediaProcessingState $state,
		?string $error,
		int $attempts,
	): void;

	/**
	 * Points the attachment at its generated preview. Only the poster path of
	 * the processing pipeline calls this; an image's thumbnail is written at
	 * upload and never changes. Unknown ids are a no-op.
	 */
	public function updateThumbnailKey(string $id, string $thumbnailKey): void;

	/**
	 * Stores the caption track location a processor wrote. Both values travel
	 * together; null clears them. Unknown ids are a no-op.
	 */
	public function updateCaptions(string $id, ?string $captionsKey, ?string $captionLanguage): void;

	/**
	 * Bytes of video one owner already stores, counted from `byte_size` of
	 * its video rows. The per-owner quota check runs on upload, so remote
	 * imports that never pass through it do not distort the number.
	 */
	public function videoBytesForOwner(string $ownerId): int;

	/**
	 * Finds an attachment imported from a remote URL, so the same media is
	 * fetched and stored at most once.
	 */
	public function findBySourceUrl(string $sourceUrl): ?Attachment;

	/**
	 * Replaces every stored column of an existing row.
	 *
	 * Only the remote revalidation path calls this: when a source URL serves
	 * new bytes, the shared attachment keeps its id — and therefore every
	 * post link — while its metadata describes the new content. Unknown ids
	 * are a no-op.
	 */
	public function update(Attachment $attachment): void;

	/**
	 * Stores the validators and byte fingerprint of the last fetch of one
	 * remote source URL. Keyed by the URL rather than the attachment id so a
	 * replaced row keeps its revalidation state.
	 */
	public function recordRemoteSource(
		string $sourceUrl,
		?string $etag,
		?string $lastModified,
		string $fingerprint,
	): void;

	/**
	 * The stored validators of one remote source URL, or null when nothing
	 * was recorded yet.
	 */
	public function remoteSourceFor(string $sourceUrl): ?RemoteMediaSource;

	/**
	 * Removes metadata for an attachment whose blobs are cleaned separately.
	 */
	public function delete(string $id): void;

	/**
	 * Unattached rows older than the retention boundary, oldest first with the
	 * id as the tie-break. A soft-deleted post still links its attachments, so
	 * its rows are not candidates.
	 *
	 * @return list<Attachment>
	 */
	public function unattachedBefore(DateTimeImmutable $before, int $limit): array;

	public function countUnattachedBefore(DateTimeImmutable $before): int;

	/**
	 * Deletes only if no post links the row at the time of the delete.
	 *
	 * @return bool whether the row was removed
	 */
	public function deleteIfUnattached(string $id): bool;

	/**
	 * The number of stored rows, used by operational cleanup checks.
	 */
	public function count(): int;

	/**
	 * @param list<string> $ids
	 *
	 * @return array<string, Attachment> keyed by attachment id
	 */
	public function findMany(array $ids): array;
}
