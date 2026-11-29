<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;

/**
 * `POST {mastodon.v2.prefix}/notifications/{group_key}/dismiss`
 *
 * Marks every unread notification of one derived group key read. Unknown
 * keys are a successful no-op, matching the reference `destroy_all`.
 */
final class MastodonDismissGroupedNotificationHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		$this->mastodon->dismissGroupedNotification(
			(string) $request->userId,
			(string) $request->attribute('group_key', ''),
		);

		return Response::empty();
	}
}
