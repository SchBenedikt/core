<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;

use function trim;

/**
 * `GET {mastodon.v2.prefix}/notifications/unread_count`
 *
 * Counts distinct notification groups among the caller's unread
 * notifications, bounded by `limit` (default 100, max 1000) like the
 * reference API.
 */
final class MastodonGroupedNotificationUnreadCountHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		$limit = $request->queryInt('limit', 100, 1, 1000);
		$groupedTypes = $this->listQuery($request, 'grouped_types');
		$types = $this->listQuery($request, 'types');
		$excludeTypes = $this->listQuery($request, 'exclude_types');
		$accountId = $request->queryParam('account_id');

		return Response::json([
			'count' => $this->mastodon->groupedNotificationUnreadCount(
				(string) $request->userId,
				$limit,
				$groupedTypes,
				$types,
				$excludeTypes,
				$accountId === null ? null : trim($accountId),
			),
		]);
	}
}
