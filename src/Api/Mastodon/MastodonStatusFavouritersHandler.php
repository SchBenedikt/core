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
 * `GET {mastodon.prefix}/statuses/{id}/favourited_by`
 *
 * `max_id` continues after the cursor account; `since_id`/`min_id` page
 * forward to newer accounts. A `Link` header carries the next page.
 */
final class MastodonStatusFavouritersHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respondAccountList(
			$request,
			fn (int $limit, ?string $maxId, ?string $sinceId, ?string $minId): array
				=> $this->mastodon->statusFavouriters(
					(string) $request->attribute('id', ''),
					$request->userId,
					$limit,
					$maxId,
					$sinceId,
					$minId,
				),
		);
	}
}
