<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Platform\Media;

use InvalidArgumentException;

/**
 * One adaptive rung of a processed video.
 *
 * `playlist` is the media playlist the host produced, with its single media
 * URI already replaced by {@see self::MEDIA_URI_PLACEHOLDER}; the core
 * substitutes the authorized media URL when it serves the playlist, so a
 * stored rung never hard-codes a host or instance address. `bytes` is the
 * rung media file itself (typically one fragmented MP4).
 */
final readonly class ProcessedRendition
{
	/**
	 * The token a processor must leave in place of the media filename inside
	 * its media playlist. Anything else is rejected before storage.
	 */
	public const MEDIA_URI_PLACEHOLDER = '{media}';

	public function __construct(
		public string $playlist,
		public string $bytes,
		public string $mimeType,
		public int $width,
		public int $height,
		public int $bandwidth,
	) {
		if ($this->playlist === '' || $this->bytes === '') {
			throw new InvalidArgumentException('A rendition needs a playlist and media bytes.');
		}

		if (!str_contains($this->playlist, self::MEDIA_URI_PLACEHOLDER)) {
			throw new InvalidArgumentException(
				'A rendition playlist must address its media through the placeholder.',
			);
		}

		if ($this->mimeType === '' || mb_strlen($this->mimeType) > 64) {
			throw new InvalidArgumentException('A rendition needs a bounded MIME type.');
		}

		if ($this->width < 1 || $this->height < 1
			|| $this->width > 10000 || $this->height > 10000
		) {
			throw new InvalidArgumentException('A rendition has invalid dimensions.');
		}

		if ($this->bandwidth < 0) {
			throw new InvalidArgumentException('A rendition bandwidth cannot be negative.');
		}
	}
}
