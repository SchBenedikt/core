<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One adaptive rung of a processed video, as stored.
 *
 * `playlist` holds the media playlist text with the media URI already
 * normalized to the `{media}` placeholder; `storageKey` is the rung's media
 * blob. The row exists only after the whole rendition was written, so a
 * playlist can never name a missing file.
 */
final readonly class MediaRendition
{
	public function __construct(
		public string $id,
		public string $attachmentId,
		public int $ordinal,
		public string $storageKey,
		public string $playlist,
		public string $mimeType,
		public int $width,
		public int $height,
		public int $bandwidth,
		public int $byteSize,
		public DateTimeImmutable $createdAt,
	) {
		if ($id === '' || mb_strlen($id) > 64) {
			throw new InvalidArgumentException('A rendition needs an id of at most 64 characters.');
		}

		if ($attachmentId === '' || mb_strlen($attachmentId) > 64) {
			throw new InvalidArgumentException('A rendition needs an attachment id.');
		}

		if ($ordinal < 0 || $ordinal > 15) {
			throw new InvalidArgumentException('A rendition ordinal is out of range.');
		}

		if ($storageKey === '' || mb_strlen($storageKey) > 512) {
			throw new InvalidArgumentException('A rendition needs a storage key.');
		}

		if ($playlist === '' || mb_strlen($playlist) > 100_000) {
			throw new InvalidArgumentException('A rendition playlist is missing or too large.');
		}

		if ($mimeType === '' || mb_strlen($mimeType) > 64) {
			throw new InvalidArgumentException('A rendition needs a bounded MIME type.');
		}

		if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000) {
			throw new InvalidArgumentException('A rendition has invalid dimensions.');
		}

		if ($bandwidth < 0) {
			throw new InvalidArgumentException('A rendition bandwidth cannot be negative.');
		}

		if ($byteSize < 1) {
			throw new InvalidArgumentException('A rendition needs media bytes.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'ordinal' => $this->ordinal,
			'mime_type' => $this->mimeType,
			'width' => $this->width,
			'height' => $this->height,
			'bandwidth' => $this->bandwidth,
			'byte_size' => $this->byteSize,
			'created_at' => Time::format($this->createdAt),
		];
	}
}
