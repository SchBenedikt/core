<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Service\MediaService;

/**
 * Media endpoints of the Mastodon compatibility API: upload, update and
 * delete of unattached owned media. Extracted verbatim from
 * MastodonService; the enablement gate and local-account guard resolve
 * through MastodonSupport.
 */

final class MastodonMedia
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly MastodonPresenter $presenter,
		private readonly ?MediaService $media,
	) {
	}

	/**
	 * Stores one image through the same MediaService the core upload route uses.
	 *
	 * A client `Idempotency-Key` becomes a deterministic internal source key.
	 * `MediaService::upload()` already re-reads an attachment by source URL
	 * before writing, so a retry returns the original row and blobs without a
	 * second table. The key is scoped to the local user.
	 *
	 * @return array<string, mixed>
	 */
	public function uploadMedia(
		string $userId,
		string $bytes,
		?string $description = null,
		?string $idempotencyKey = null,
		?string $declaredMimeType = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$this->requireMedia();

		$sourceUrl = $idempotencyKey === null
			? null
			: 'urn:alohasocial:mastodon-media:' . hash('sha256', $userId . "\0" . $idempotencyKey);

		try {
			$attachment = $this->media->upload(
				ownerId: $userId,
				bytes: $bytes,
				altText: $description,
				declaredMimeType: $declaredMimeType,
				sourceUrl: $sourceUrl,
			);
		} catch (StorageException) {
			throw new MastodonRequestException(
				503,
				'media_storage_unavailable',
				'The media file could not be stored.',
			);
		}

		return $this->presenter->media($this->media->present($attachment));
	}

	/**
	 * Updates the description of an unattached attachment the caller owns.
	 *
	 * Mastodon only exposes metadata updates before the media is attached to a
	 * status. Keeping the same rule here means a published post cannot keep a
	 * link to an attachment whose description later changed.
	 *
	 * @return array<string, mixed>
	 */
	public function updateMedia(
		string $userId,
		string $mediaId,
		bool $hasDescription,
		?string $description,
		bool $hasFocus = false,
		?float $focusX = null,
		?float $focusY = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$media = $this->requireMedia();

		$attachment = $this->ownedUnattachedMedia($media, $userId, $mediaId);
		if ($hasDescription) {
			$attachment = $media->updateAltText($attachment, $description);
		}

		if ($hasFocus) {
			$attachment = $media->updateFocus($attachment, $focusX, $focusY);
		}

		return $this->presenter->media($media->present($attachment));
	}

	/**
	 * Deletes an unattached attachment the caller owns.
	 *
	 * A missing or foreign id is hidden as 404. An attached attachment is a
	 * 422 because Mastodon distinguishes that usage conflict explicitly.
	 */
	public function deleteMedia(string $userId, string $mediaId): void
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$media = $this->requireMedia();

		$attachment = $media->find($mediaId);
		if ($attachment === null || $attachment->ownerId !== $userId) {
			throw new MastodonRequestException(404, 'not_found', 'Media attachment not found.');
		}

		if ($media->isAttachedToPost($attachment)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Media attachment is currently used by a status.',
			);
		}

		$media->discard($attachment);
	}

	private function ownedUnattachedMedia(
		MediaService $media,
		string $userId,
		string $mediaId,
	): Attachment {
		$attachment = $media->find($mediaId);
		if ($attachment === null
			|| $attachment->ownerId !== $userId
			|| $media->isAttachedToPost($attachment)
		) {
			throw new MastodonRequestException(404, 'not_found', 'Media attachment not found.');
		}

		return $attachment;
	}

	public function requireMedia(): MediaService
	{
		if ($this->media === null) {
			throw new MastodonRequestException(
				503,
				'media_not_configured',
				'Media storage is not configured.',
			);
		}

		return $this->media;
	}

}
