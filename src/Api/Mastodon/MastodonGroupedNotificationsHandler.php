<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonService;

use function trim;

/**
 * `GET {mastodon.v2.prefix}/notifications`
 *
 * Mastodon API v2 grouped notifications. Groups are derived per request from
 * the fetched page; `expand_accounts` accepts `all` (default) or
 * `partial_avatars`.
 */
final class MastodonGroupedNotificationsHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		$limit = $this->mastodon->clamp($request->queryInt(
			'limit',
			MastodonService::DEFAULT_LIMIT,
			1,
			MastodonService::MAX_LIMIT,
		));
		$types = $this->listQuery($request, 'types');
		$excludeTypes = $this->listQuery($request, 'exclude_types');
		$expandAccounts = $request->queryParam('expand_accounts') === 'partial_avatars'
			? 'partial_avatars'
			: 'all';
		$groupedTypes = $this->listQuery($request, 'grouped_types');
		$accountId = $request->queryParam('account_id');

		$oldestId = null;
		$envelope = $this->mastodon->groupedNotifications(
			(string) $request->userId,
			$limit,
			$request->queryParam('max_id'),
			$request->queryParam('since_id'),
			$request->queryParam('min_id'),
			$types,
			$excludeTypes,
			$expandAccounts,
			$groupedTypes,
			$oldestId,
			$accountId === null ? null : trim($accountId),
		);

		$response = Response::json($envelope);
		if ($envelope['notification_groups'] === [] || $oldestId === null) {
			return $response;
		}

		$extra = [];
		if ($types !== []) {
			$extra['types'] = $types;
		}
		if ($excludeTypes !== []) {
			$extra['exclude_types'] = $excludeTypes;
		}
		if ($expandAccounts !== 'all') {
			$extra['expand_accounts'] = $expandAccounts;
		}
		if ($groupedTypes !== []) {
			$extra['grouped_types'] = $groupedTypes;
		}
		if ($accountId !== null && trim($accountId) !== '') {
			$extra['account_id'] = trim($accountId);
		}

		return $response->withHeader('Link', $this->nextLink(
			$request,
			$oldestId,
			$limit,
			$extra,
		));
	}
}
