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
use AlohaSocial\Core\Service\FeedMarkerService;
use InvalidArgumentException;

/**
 * `GET /api/v1/markers/{feed}`
 *
 * The caller's read anchor for one feed, or `marker: null` when nothing was
 * recorded. Feeds are private per account: another user's marker is simply
 * absent, never an error.
 */
final class ShowFeedMarkerHandler implements Handler
{
	public function __construct(
		private readonly FeedMarkerService $markers,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$feed = (string) $request->attribute('feed', '');
		try {
			$marker = $this->markers->marker($userId, $feed);
		} catch (InvalidArgumentException) {
			throw HttpException::validationFailed(['feed' => 'Unknown feed marker name.']);
		}

		return Response::json([
			'feed' => $feed,
			'marker' => $marker === null ? null : [
				'anchor_post_id' => $marker->anchorPostId,
				'anchor_at' => $marker->anchorAt->format('Y-m-d\TH:i:s\Z'),
				'updated_at' => $marker->updatedAt->format('Y-m-d\TH:i:s\Z'),
			],
		]);
	}
}
