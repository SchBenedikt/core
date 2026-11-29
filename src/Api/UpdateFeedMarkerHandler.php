<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Timeline\FeedMarker;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\FeedMarkerService;
use DateTimeImmutable;
use InvalidArgumentException;

use function is_string;

/**
 * `PUT /api/v1/markers/{feed}`
 *
 * Body `{anchor_post_id, anchor_at}` advances the read anchor — monotonically,
 * so a stale device cannot rewind it — and `{reset: true}` clears it. The
 * response always carries the effective marker.
 */
final class UpdateFeedMarkerHandler implements Handler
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
		$body = $request->json();

		try {
			if (($body['reset'] ?? null) === true) {
				$this->markers->reset($userId, $feed);
				return Response::json(['feed' => $feed, 'marker' => null]);
			}

			$postId = $body['anchor_post_id'] ?? null;
			$anchorAt = $body['anchor_at'] ?? null;
			if (!is_string($postId) || $postId === '' || strlen($postId) > FeedMarker::MAX_POST_ID_LENGTH
				|| !is_string($anchorAt) || $anchorAt === ''
			) {
				throw HttpException::validationFailed([
					'anchor' => 'Send anchor_post_id and anchor_at, or reset.',
				]);
			}

			try {
				$at = new DateTimeImmutable($anchorAt);
			} catch (\Exception) {
				throw HttpException::validationFailed(['anchor_at' => 'Use an ISO-8601 timestamp.']);
			}

			$marker = $this->markers->advance($userId, $feed, $postId, $at);
		} catch (InvalidArgumentException $exception) {
			throw HttpException::validationFailed(['feed' => $exception->getMessage()]);
		}

		return Response::json([
			'feed' => $feed,
			'marker' => [
				'anchor_post_id' => $marker->anchorPostId,
				'anchor_at' => $marker->anchorAt->format('Y-m-d\TH:i:s\Z'),
				'updated_at' => $marker->updatedAt->format('Y-m-d\TH:i:s\Z'),
			],
		]);
	}
}
