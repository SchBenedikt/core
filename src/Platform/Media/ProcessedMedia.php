<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Platform\Media;

use InvalidArgumentException;

use function count;

/**
 * The result of one host-side media processing run.
 *
 * Everything here is derived data: the stored original is never replaced,
 * so a processor that returns nothing still leaves a playable upload. A
 * processor returns `null` renditions and no poster when it had nothing to
 * add — the attachment then simply finishes `Ready`.
 */
final readonly class ProcessedMedia
{
	public const MAX_RENDITIONS = 4;

	public const MAX_CAPTION_LENGTH = 200_000;

	/**
	 * @param list<ProcessedRendition> $renditions
	 */
	public function __construct(
		public ?string $posterMimeType = null,
		public ?string $posterBytes = null,
		public array $renditions = [],
		public ?string $captions = null,
		public string $captionLanguage = '',
	) {
		if (count($this->renditions) > self::MAX_RENDITIONS) {
			throw new InvalidArgumentException('A media processing run may not write more than '
				. self::MAX_RENDITIONS . ' renditions.');
		}

		if (($this->posterMimeType === null) !== ($this->posterBytes === null)) {
			throw new InvalidArgumentException('A poster needs both a MIME type and bytes.');
		}

		if ($this->posterBytes !== null && $this->posterBytes === '') {
			throw new InvalidArgumentException('A poster needs bytes.');
		}

		if ($this->captions !== null) {
			if ($this->captions === '' || mb_strlen($this->captions) > self::MAX_CAPTION_LENGTH) {
				throw new InvalidArgumentException('Captions must be bounded WebVTT text.');
			}

			if ($this->captionLanguage === '' || mb_strlen($this->captionLanguage) > 35) {
				throw new InvalidArgumentException('Captions need a bounded language tag.');
			}
		} elseif ($this->captionLanguage !== '') {
			throw new InvalidArgumentException('A caption language without captions is meaningless.');
		}
	}
}
