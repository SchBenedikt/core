<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Platform\Media\MediaProbe;
use AlohaSocial\Core\Platform\Media\ProbedMedia;

/**
 * Reports every non-empty upload as a small MPEG audio stream.
 *
 * Audio needs no thumbnail and no transcoder, so {@see MediaService::upload()}
 * exercises its blob/metadata write path without image fixtures.
 */
final class FixedMediaProbe implements MediaProbe
{
	public function probe(string $bytes): ?ProbedMedia
	{
		if ($bytes === '') {
			return null;
		}

		return new ProbedMedia(
			mimeType: 'audio/mpeg',
			kind: MediaKind::Audio,
			durationSeconds: 1,
		);
	}
}
