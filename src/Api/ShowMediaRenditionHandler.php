<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\MediaAccess;
use AlohaSocial\Core\Service\MediaAccessDecision;
use AlohaSocial\Core\Service\MediaService;

use function strlen;

/**
 * `GET /api/v1/media/{id}/renditions/{ordinal}`
 *
 * The media playlist of one adaptive rung. The stored `{media}` placeholder
 * is resolved here to the authorized media URL, so a player only ever sees
 * same-origin addresses it is already allowed to fetch.
 */
final class ShowMediaRenditionHandler implements Handler
{
	public function __construct(
		private readonly ?MediaService $media,
		private readonly ?MediaAccess $access = null,
	) {
	}

	public function handle(Request $request): Response
	{
		[$attachment, $decision] = $this->authorized($request);
		$ordinal = $this->ordinal($request);

		$playlist = $this->media?->renditionPlaylist($attachment, $ordinal);
		if ($playlist === null) {
			throw HttpException::notFound('Media rendition not found.');
		}

		return new Response(200, [
			'Content-Type' => ShowMediaPlaylistHandler::PLAYLIST_TYPE,
			'Content-Length' => (string) strlen($playlist),
			'Cache-Control' => $decision->publiclyCacheable
				? 'public, max-age=31536000, immutable'
				: 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		], $playlist);
	}

	/**
	 * @return array{0: Attachment, 1: MediaAccessDecision}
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

	private function ordinal(Request $request): int
	{
		$ordinal = (int) $request->attribute('ordinal', '-1');
		if ($ordinal < 0 || $ordinal > 15) {
			throw HttpException::notFound('Media rendition not found.');
		}

		return $ordinal;
	}
}
