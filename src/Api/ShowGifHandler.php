<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Service\MediaAccess;
use AlohaSocial\Core\Service\MediaService;

use function strlen;

/**
 * `GET /api/v1/gif/{slug}`
 *
 * The bytes behind a catalog slug, cached for a day. Unauthenticated, like
 * `/api/v1/emoji/{shortcode}`: the picker draws a grid of these and they are
 * the same bytes for everybody on the instance.
 *
 * Catalog attachments live in the same attachment/blob pipeline as post
 * media, so the bytes carry the same sniffed `Content-Type` and `nosniff`
 * header, and the read is evaluated through {@see MediaAccess}: catalog
 * attachments are unattached by design and therefore publicly cacheable.
 */
final class ShowGifHandler implements Handler
{
	public function __construct(
		private readonly ?GifCatalog $catalog,
		private readonly ?MediaService $media,
		private readonly ?MediaAccess $access = null,
	) {
	}

	public function handle(Request $request): Response
	{
		if ($this->catalog === null || $this->media === null) {
			throw new HttpException(503, 'gif_not_configured', 'GIF storage is not configured.');
		}

		$slug = (string) $request->attribute('slug', '');
		$gif = $this->catalog->find($slug);
		if ($gif === null) {
			throw HttpException::notFound('GIF not found.');
		}

		$attachment = $this->media->find($gif->attachmentId);
		if ($attachment === null) {
			throw HttpException::notFound('GIF not found.');
		}

		// Catalog attachments are unattached by design, so MediaAccess permits
		// them publicly — but the check stays so a host that links a catalog
		// picture to a restricted post cannot leak it through this route.
		$decision = $this->access?->evaluate($attachment, $request->userId);
		if ($decision === null || !$decision->allowed) {
			throw HttpException::notFound('GIF not found.');
		}

		try {
			$bytes = $this->media->read($attachment, false);
		} catch (StorageException) {
			throw HttpException::notFound('GIF not found.');
		}

		return new Response(200, [
			'Content-Type' => $attachment->mimeType,
			'Content-Length' => (string) strlen($bytes),
			// A slug's picture is stable per instance; a day of shared cache
			// matches how the picker treats catalog entries.
			'Cache-Control' => 'public, max-age=86400',
			'X-Content-Type-Options' => 'nosniff',
			'Content-Disposition' => 'inline; filename="' . $gif->slug . '.' . $attachment->extension() . '"',
		], $bytes);
	}
}
