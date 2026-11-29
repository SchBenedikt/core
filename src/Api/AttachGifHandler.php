<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\ApiVersion;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Service\GifNotFoundException;
use AlohaSocial\Core\Service\GifService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ValidationException;

use function is_string;
use function rawurlencode;
use function trim;

/**
 * `POST /api/v1/media/from-gif`
 *
 * Attaches a catalog picture to a post being written, and answers the
 * `MediaAttachment` the composer holds on to. The copy goes through the same
 * `MediaService::upload()` an upload and a remote fetch go through, so the
 * sniffing, the size guard and the resizing are one path rather than three
 * that can drift — and a copy rather than a reference, so an administrator
 * taking something out of the library cannot empty a post that has already
 * federated.
 *
 * Accepts a JSON or form body with `slug` (required) and `description`
 * (optional alt text; the catalog title is used when absent).
 */
final class AttachGifHandler implements Handler
{
	public function __construct(
		private readonly ?GifService $gifs,
		private readonly ?MediaService $media,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		if ($this->gifs === null || $this->media === null) {
			throw new HttpException(503, 'gif_not_configured', 'GIF storage is not configured.');
		}

		$payload = $request->payload();

		$slug = trim((string) ($payload['slug'] ?? ''));
		if ($slug === '') {
			throw HttpException::validationFailed(['slug' => 'A GIF slug is required.']);
		}

		$description = $payload['description'] ?? null;
		if (is_string($description)) {
			$description = trim($description);
			if ($description === '') {
				$description = null;
			}
		} else {
			$description = null;
		}

		try {
			$attachment = $this->gifs->attach($userId, $slug, $description);
		} catch (GifNotFoundException) {
			throw HttpException::notFound('GIF not found.');
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		} catch (StorageException) {
			throw new HttpException(503, 'media_storage_unavailable', 'The media file could not be stored.');
		}

		return Response::json(
			['attachment' => $this->media->present($attachment)],
			201,
			['Location' => ApiVersion::BASE_PATH . '/media/' . rawurlencode($attachment->id)],
		);
	}
}
