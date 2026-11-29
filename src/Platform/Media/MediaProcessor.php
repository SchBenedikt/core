<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Platform\Media;

/**
 * Optional post-upload media processing, implemented by a host with ffmpeg
 * or an equivalent toolchain.
 *
 * The core never shells out and never requires this port: without a
 * processor a video stays `Ready` with its original bytes and no derived
 * objects, exactly like a host without ffmpeg. When one is installed, the
 * upload stores the original first and a `media.process` job asks the
 * processor for a poster frame, adaptive renditions (HLS media playlists
 * plus their media files) and optional WebVTT captions. Everything the
 * processor returns is derived data — a failure leaves the original
 * untouched and marks the attachment `Failed` after the queue's retries.
 *
 * Implementations must bound their own runtime and memory; the core cannot
 * interrupt a decoder, it can only refuse the result.
 */
interface MediaProcessor
{
	/**
	 * @throws MediaProcessingException when the source cannot be processed
	 */
	public function process(string $sourceBytes, ProbedMedia $source): ProcessedMedia;
}
