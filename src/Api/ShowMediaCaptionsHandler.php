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
 * `GET /api/v1/media/{id}/captions`
 *
 * The WebVTT caption track produced by the processing run, served as text.
 * Same authorization decision as the media route; a video without captions
 * answers 404 rather than an empty document.
 */
final class ShowMediaCaptionsHandler implements Handler
{
	public function __construct(
		private readonly ?MediaService $media,
		private readonly ?MediaAccess $access = null,
	) {
	}

	public function handle(Request $request): Response
	{
		[$attachment, $decision] = $this->authorized($request);

		$captions = $this->media?->readCaptions($attachment);
		if ($captions === null) {
			throw HttpException::notFound('Media captions not found.');
		}

		return new Response(200, [
			'Content-Type' => 'text/vtt; charset=utf-8',
			'Content-Length' => (string) strlen($captions),
			'Cache-Control' => $decision->publiclyCacheable
				? 'public, max-age=31536000, immutable'
				: 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		], $captions);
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
}
