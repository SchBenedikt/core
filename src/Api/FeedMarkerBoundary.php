<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Timeline\FeedMarker;
use AlohaSocial\Core\Service\FeedMarkerService;

/**
 * The `read_boundary` block timeline responses carry for a signed-in reader.
 *
 * It names the feed's stored read anchor so the client can draw the "new
 * since last read" divider on the page it just fetched — posts newer than
 * the anchor are unread. The boundary is informational only: fetching a
 * timeline never moves the marker.
 */
final class FeedMarkerBoundary
{
	/**
	 * @return array{feed: string, anchor_post_id: string, anchor_at: string}|null
	 */
	public static function present(?FeedMarkerService $markers, ?string $userId, string $feed): ?array
	{
		if ($markers === null || $userId === null) {
			return null;
		}

		$marker = $markers->boundary($userId, $feed);

		return $marker === null ? null : self::shape($marker);
	}

	/**
	 * @return array{feed: string, anchor_post_id: string, anchor_at: string}
	 */
	public static function shape(FeedMarker $marker): array
	{
		return [
			'feed' => $marker->feed,
			'anchor_post_id' => $marker->anchorPostId,
			'anchor_at' => $marker->anchorAt->format('Y-m-d\TH:i:s\Z'),
		];
	}
}
