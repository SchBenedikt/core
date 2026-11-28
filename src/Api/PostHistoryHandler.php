<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\PostService;

/**
 * `GET /api/v1/posts/{id}/history`
 *
 * Every version the post has been through, oldest first, ending with the
 * version that is live now. The service applies the same visibility rule as
 * the detail read, so a post the viewer may not read answers 404 before any
 * revision is looked at.
 */
final class PostHistoryHandler implements Handler
{
	public function __construct(
		private readonly PostService $posts,
		private readonly ?MediaService $media = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$id = (string) $request->attribute('id', '');

		try {
			$entries = $this->posts->history($id, $request->userId);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		}

		// One batched lookup for every attachment id any revision references;
		// each entry keeps its own ordering and drops ids that no longer
		// resolve.
		$allIds = [];
		foreach ($entries as $entry) {
			foreach ($entry['attachment_ids'] as $attachmentId) {
				$allIds[$attachmentId] = true;
			}
		}
		$media = $this->media?->presentAttachments(array_keys($allIds)) ?? [];

		foreach ($entries as &$entry) {
			$attachments = [];
			foreach ($entry['attachment_ids'] as $attachmentId) {
				if (isset($media[$attachmentId])) {
					$attachments[] = $media[$attachmentId];
				}
			}
			$entry['media_attachments'] = $attachments;
		}
		unset($entry);

		return Response::json(['history' => $entries]);
	}
}
