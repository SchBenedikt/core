<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\MediaRendition;
use AlohaSocial\Core\Http\ByteRange;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\MediaAccess;
use AlohaSocial\Core\Service\MediaAccessDecision;
use AlohaSocial\Core\Service\MediaService;

use function strlen;

/**
 * `GET /api/v1/media/{id}/renditions/{ordinal}/media`
 *
 * Serves the bytes of one adaptive rung, honoring a single `bytes=` range
 * request: a satisfiable range answers `206` with `Content-Range`, an
 * unsatisfiable one `416`. The response is the same authorization decision
 * as the media route itself.
 */
final class ShowMediaRenditionMediaHandler implements Handler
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

		$rendition = $this->media?->rendition($attachment, $ordinal);
		if ($rendition === null) {
			throw HttpException::notFound('Media rendition not found.');
		}

		$size = $rendition->byteSize;
		[$status, $offset, $length, $contentRange] = ByteRange::parse(
			$request->headers['range'] ?? null,
			$size,
		);
		if ($status === ByteRange::STATUS_UNSATISFIABLE) {
			return new Response(416, [
				'Content-Range' => 'bytes */' . $size,
				'Accept-Ranges' => 'bytes',
			], '');
		}

		$bytes = $this->media?->readRendition($rendition, $offset, $length) ?? '';

		$headers = [
			'Content-Type' => $rendition->mimeType,
			'Content-Length' => (string) strlen($bytes),
			'Accept-Ranges' => 'bytes',
			'Cache-Control' => $decision->publiclyCacheable
				? 'public, max-age=31536000, immutable'
				: 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		];
		if ($status === ByteRange::STATUS_PARTIAL && $contentRange !== null) {
			$headers['Content-Range'] = $contentRange;
		}

		return new Response($status, $headers, $bytes);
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
