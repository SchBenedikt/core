<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Service\MediaAccess;
use AlohaSocial\Core\Service\MediaService;

use function strlen;

/**
 * `GET /api/v1/emoji/{shortcode}`
 *
 * The stable public image URL behind every catalog emoji. The shortcode
 * resolves regardless of picker visibility — hiding an emoji removes it from
 * pickers, not from posts that already use it.
 *
 * Emoji icons live in the same attachment/blob pipeline as post media, so the
 * bytes carry the same sniffed `Content-Type` and `nosniff` header, and the
 * read is evaluated through {@see MediaAccess}: catalog attachments are
 * unattached by design and therefore publicly cacheable, exactly like the
 * media route treats them.
 */
final class ShowEmojiHandler implements Handler
{
	public function __construct(
		private readonly ?EmojiCatalog $catalog,
		private readonly ?MediaService $media,
		private readonly ?MediaAccess $access = null,
	) {
	}

	public function handle(Request $request): Response
	{
		if ($this->catalog === null || $this->media === null) {
			throw new HttpException(503, 'emoji_not_configured', 'Emoji storage is not configured.');
		}

		$shortcode = (string) $request->attribute('shortcode', '');
		$emoji = $this->catalog->find($shortcode);
		if ($emoji === null) {
			throw HttpException::notFound('Emoji not found.');
		}

		$attachment = $this->media->find($emoji->attachmentId);
		if ($attachment === null) {
			throw HttpException::notFound('Emoji not found.');
		}

		// Emoji attachments are unattached by design, so MediaAccess permits
		// them publicly — but the check stays so a host that links an emoji
		// icon to a restricted post cannot leak it through this route.
		$decision = $this->access?->evaluate($attachment, $request->userId);
		if ($decision === null || !$decision->allowed) {
			throw HttpException::notFound('Emoji not found.');
		}

		try {
			$bytes = $this->media->read($attachment, false);
		} catch (StorageException) {
			throw HttpException::notFound('Emoji not found.');
		}

		return new Response(200, [
			'Content-Type' => $attachment->mimeType,
			'Content-Length' => (string) strlen($bytes),
			// A shortcode's icon is stable per instance; a day of shared cache
			// matches how peers and clients treat emoji images.
			'Cache-Control' => 'public, max-age=86400',
			'X-Content-Type-Options' => 'nosniff',
			'Content-Disposition' => 'inline; filename="' . $emoji->shortcode . '.' . $attachment->extension() . '"',
		], $bytes);
	}
}
