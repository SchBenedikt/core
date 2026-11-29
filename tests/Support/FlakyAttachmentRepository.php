<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\Media\RemoteMediaSource;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use DateTimeImmutable;

/**
 * An attachment repository that can fail the next metadata insert.
 *
 * Media uploads write a blob first and the attachment row second; the
 * service relies on the insert throwing to trigger blob cleanup. Arming
 * this decorator reproduces that failure deterministically so the suite
 * can prove no blob or row survives it. The attempted attachment is kept
 * so a test can name the storage keys that must be gone afterwards.
 */
final class FlakyAttachmentRepository implements AttachmentRepository
{
	private bool $failInsert = false;

	private ?Attachment $lastAttempt = null;

	public function __construct(
		private readonly AttachmentRepository $inner,
	) {
	}

	public function armInsertFailure(bool $armed): void
	{
		$this->failInsert = $armed;
	}

	/** The attachment whose insert was armed to fail, for key assertions. */
	public function lastAttempt(): ?Attachment
	{
		return $this->lastAttempt;
	}

	public function insert(Attachment $attachment): void
	{
		if ($this->failInsert) {
			$this->failInsert = false;
			$this->lastAttempt = $attachment;

			throw new DatabaseException('The injected attachment insert failure.');
		}

		$this->inner->insert($attachment);
	}

	public function find(string $id): ?Attachment
	{
		return $this->inner->find($id);
	}

	public function updateAltText(string $id, ?string $altText): void
	{
		$this->inner->updateAltText($id, $altText);
	}

	public function updateFocus(string $id, ?float $focusX, ?float $focusY): void
	{
		$this->inner->updateFocus($id, $focusX, $focusY);
	}

	public function updateProcessing(
		string $id,
		MediaProcessingState $state,
		?string $error,
		int $attempts,
	): void {
		$this->inner->updateProcessing($id, $state, $error, $attempts);
	}

	public function updateThumbnailKey(string $id, string $thumbnailKey): void
	{
		$this->inner->updateThumbnailKey($id, $thumbnailKey);
	}

	public function updateCaptions(string $id, ?string $captionsKey, ?string $captionLanguage): void
	{
		$this->inner->updateCaptions($id, $captionsKey, $captionLanguage);
	}

	public function videoBytesForOwner(string $ownerId): int
	{
		return $this->inner->videoBytesForOwner($ownerId);
	}

	public function findBySourceUrl(string $sourceUrl): ?Attachment
	{
		return $this->inner->findBySourceUrl($sourceUrl);
	}

	public function update(Attachment $attachment): void
	{
		$this->inner->update($attachment);
	}

	public function recordRemoteSource(
		string $sourceUrl,
		?string $etag,
		?string $lastModified,
		string $fingerprint,
	): void {
		$this->inner->recordRemoteSource($sourceUrl, $etag, $lastModified, $fingerprint);
	}

	public function remoteSourceFor(string $sourceUrl): ?RemoteMediaSource
	{
		return $this->inner->remoteSourceFor($sourceUrl);
	}

	public function delete(string $id): void
	{
		$this->inner->delete($id);
	}

	public function unattachedBefore(DateTimeImmutable $before, int $limit): array
	{
		return $this->inner->unattachedBefore($before, $limit);
	}

	public function countUnattachedBefore(DateTimeImmutable $before): int
	{
		return $this->inner->countUnattachedBefore($before);
	}

	public function deleteIfUnattached(string $id): bool
	{
		return $this->inner->deleteIfUnattached($id);
	}

	public function count(): int
	{
		return $this->inner->count();
	}

	public function findMany(array $ids): array
	{
		return $this->inner->findMany($ids);
	}
}
