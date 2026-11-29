<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonService;

/**
 * `GET {mastodon.v2.prefix}/notifications/{group_key}`
 *
 * One grouped-notifications envelope for a single derived group key, in
 * the same shape as the v2 index.
 */
final class MastodonGroupedNotificationHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		$expandAccounts = $request->queryParam('expand_accounts') === 'partial_avatars'
			? 'partial_avatars'
			: 'all';

		$envelope = $this->mastodon->groupedNotification(
			(string) $request->userId,
			(string) $request->attribute('group_key', ''),
			$expandAccounts,
		);
		if ($envelope === null) {
			throw HttpException::notFound('Notification group not found.');
		}

		return Response::json($envelope);
	}
}
