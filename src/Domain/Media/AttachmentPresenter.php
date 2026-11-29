<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use AlohaSocial\Core\Domain\Post\Post;

/**
 * Serializes a post's attachments for an ActivityStreams document.
 *
 * The protocol layer owns the shape of the document; a presenter owns the
 * media URLs, because only the media side knows how an attachment is served.
 * The two stay separate so a note can be built for delivery and for the
 * outbox from the same code without the protocol depending on storage.
 */
interface AttachmentPresenter
{
	/**
	 * The `attachment` entries of a post, in the order the post links them.
	 *
	 * Only a post whose audience is public publishes these URLs: the media
	 * route is unauthenticated, so a followers-only or direct post must not
	 * send raw blob links that whoever holds them can open.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function presentActivityAttachments(Post $post): array;

	/**
	 * The media facts a peer-specific `Video` object needs, or null when the
	 * post is not exactly one video attachment or lacks what strict peers
	 * require: a playable duration and a poster image.
	 *
	 * The returned shape is deliberately raw facts — the protocol layer owns
	 * how they become ActivityStreams fields:
	 *
	 * - `media_type`, `url`: the file's MIME type and serving URL
	 * - `width`, `height`, `size`: probed dimensions and byte size
	 * - `duration_seconds`: playback length, always > 0
	 * - `icon`: a ready `Image` object for the poster, with declared size
	 * - `alt`: the author's description, when given
	 *
	 * @return array{
	 *   media_type: string,
	 *   url: string,
	 *   width: int,
	 *   height: int,
	 *   size: int,
	 *   duration_seconds: int,
	 *   icon: array<string, mixed>,
	 *   alt: ?string,
	 * }|null
	 */
	public function presentActivityVideo(Post $post): ?array;
}
