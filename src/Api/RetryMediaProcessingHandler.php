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
use AlohaSocial\Core\Platform\Media\MediaProcessingException;
use AlohaSocial\Core\Service\MediaService;

/**
 * `POST /api/v1/media/{id}/processing/retry`
 *
 * Owner-only: moves a failed or cancelled attachment back to `pending` and
 * re-enqueues the processing job. Any other state — including a run already
 * in flight — answers 422 rather than queueing duplicate work.
 */
final class RetryMediaProcessingHandler implements Handler
{
	public function __construct(
		private readonly ?MediaService $media,
	) {
	}

	public function handle(Request $request): Response
	{
		if ($this->media === null) {
			throw new HttpException(503, 'media_not_configured', 'Media storage is not configured.');
		}
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized('Authentication required.');
		}

		$attachment = $this->owned($request, $userId);

		try {
			$this->media?->retryProcessing($attachment);
		} catch (MediaProcessingException) {
			throw new HttpException(422, 'invalid_media_state', 'The attachment cannot be retried in its current state.');
		}

		$fresh = $this->media?->find($attachment->id) ?? $attachment;
		return Response::json(['processing' => $this->media?->processingStatus($fresh)]);
	}

	private function owned(Request $request, string $userId): Attachment
	{
		$attachment = $this->media?->find((string) $request->attribute('id', ''));
		if ($attachment === null || $attachment->ownerId !== $userId) {
			throw HttpException::notFound('Media not found.');
		}

		return $attachment;
	}
}
