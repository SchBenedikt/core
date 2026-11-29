<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use function in_array;

/**
 * Where one attachment sits in the optional post-upload processing pipeline.
 *
 * Still images and audio never enter it: they are `Ready` the moment their
 * row exists. A video is `Pending` only while a host `MediaProcessor` has
 * work queued — poster frame, HLS renditions, captions — and `Ready` again
 * once that work is stored or once the queue gives up (`Failed`). The
 * original bytes are servable in every state; processing only adds derived
 * objects, so a stuck pipeline never blocks the upload itself.
 */
enum MediaProcessingState: string
{
	case Pending = 'pending';

	case Processing = 'processing';

	case Ready = 'ready';

	case Failed = 'failed';

	case Cancelled = 'cancelled';

	/**
	 * The legal next states. `Ready` and the terminal failure/cancel states
	 * only move when a human asks for a retry; a worker may not resurrect a
	 * cancelled upload on its own.
	 */
	public function canTransitionTo(self $next): bool
	{
		return match ($this) {
			self::Pending => in_array($next, [self::Processing, self::Cancelled], true),
			self::Processing => in_array($next, [self::Ready, self::Failed, self::Cancelled], true),
			self::Failed, self::Cancelled => $next === self::Pending,
			self::Ready => false,
		};
	}

	/**
	 * Stored rows and older payloads may carry no state at all; they read as
	 * `Ready` because every upload that predates the pipeline was fully
	 * usable when it was written.
	 */
	public static function fromStored(?string $value): self
	{
		return self::tryFrom((string) $value) ?? self::Ready;
	}
}
