<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\MediaAccess;
use AlohaSocial\Core\Service\MediaAccessDecision;
use AlohaSocial\Core\Service\MediaService;

/**
 * `GET /api/v1/media/{id}/playlist`
 *
 * The HLS master playlist over the attachment's stored renditions. It is
 * derived from the rendition rows on every read, so the advertised ladder
 * always matches what is actually stored. Authorization is the media
 * route's: private renditions answer the same 404 as private bytes.
 */
final class ShowMediaPlaylistHandler implements Handler
{
	public const PLAYLIST_TYPE = 'application/vnd.apple.mpegurl';

	public function __construct(
		private readonly ?MediaService $media,
		private readonly ?MediaAccess $access = null,
	) {
	}

	public function handle(Request $request): Response
	{
		[$attachment, $decision] = $this->authorized($request);

		$playlist = $this->media?->masterPlaylist($attachment);
		if ($playlist === null) {
			throw HttpException::notFound('Media playlist not found.');
		}

		return new Response(200, [
			'Content-Type' => self::PLAYLIST_TYPE,
			'Content-Length' => (string) strlen($playlist),
			'Cache-Control' => $this->cacheControl($decision),
			'X-Content-Type-Options' => 'nosniff',
		], $playlist);
	}

	/**
	 * @return array{0: \AlohaSocial\Core\Domain\Media\Attachment, 1: MediaAccessDecision}
	 */
	private function authorized(Request $request): array
	{
		if ($this->media === null) {
			throw new HttpException(503, 'media_not_configured', 'Media storage is not configured.');
		}

		$attachment = $this->media->find((string) $request->attribute('id', ''));
		if ($attachment === null) {
			throw HttpException::notFound('Media not found.');
		}

		$decision = $this->access?->evaluate($attachment, $request->userId);
		if ($decision === null || !$decision->allowed) {
			throw HttpException::notFound('Media not found.');
		}

		return [$attachment, $decision];
	}

	private function cacheControl(MediaAccessDecision $decision): string
	{
		return $decision->publiclyCacheable
			? 'public, max-age=31536000, immutable'
			: 'private, no-store';
	}
}
