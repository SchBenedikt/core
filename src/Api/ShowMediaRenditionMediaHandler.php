<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\MediaRendition;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\MediaAccess;
use AlohaSocial\Core\Service\MediaAccessDecision;
use AlohaSocial\Core\Service\MediaService;

use function preg_match;
use function substr;
use function strlen;
use function strtolower;
use function trim;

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
		[$status, $offset, $length, $contentRange] = $this->range($request, $size);
		if ($status === 416) {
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
		if ($status === 206 && $contentRange !== null) {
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

	/**
	 * Parse `Range: bytes=start-end` (open-ended and suffix forms allowed).
	 * Multi-range requests and malformed headers are ignored per RFC 9110;
	 * a well-formed but unsatisfiable range answers 416.
	 *
	 * @return array{0: int, 1: int, 2: int, 3: string|null}
	 *         [status, offset, length, Content-Range]
	 */
	private function range(Request $request, int $size): array
	{
		$header = $request->headers['range'] ?? null;
		if (!is_string($header)) {
			return [200, 0, max(0, $size), null];
		}

		$header = trim($header);
		if (!str_starts_with(strtolower($header), 'bytes=')) {
			return [200, 0, max(0, $size), null];
		}

		$spec = trim(substr($header, 6));
		if ($spec === '' || str_contains($spec, ',')) {
			return [200, 0, max(0, $size), null];
		}

		if (preg_match('/^(\d*)-(\d*)$/', $spec, $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
			return [200, 0, max(0, $size), null];
		}

		if ($matches[1] === '') {
			$suffix = (int) $matches[2];
			if ($suffix < 1) {
				return [416, 0, 0, null];
			}
			$offset = max(0, $size - $suffix);
			$length = $size - $offset;
		} else {
			$start = (int) $matches[1];
			$end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
			if ($start >= $size || $start > $end) {
				return [416, 0, 0, null];
			}
			$offset = $start;
			$length = $end - $start + 1;
		}

		return [206, $offset, $length, 'bytes ' . $offset . '-' . ($offset + $length - 1) . '/' . $size];
	}
}
