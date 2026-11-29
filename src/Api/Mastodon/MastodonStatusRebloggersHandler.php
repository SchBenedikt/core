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
 * `GET {mastodon.prefix}/statuses/{id}/rebloggers`
 */
final class MastodonStatusRebloggersHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->statusRebloggers(
			(string) $request->attribute('id', ''),
			$request->userId,
			$this->mastodon->clamp($request->queryInt('limit', 40, 1, 1000)),
		));
	}
}
