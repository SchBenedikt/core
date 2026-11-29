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
 * `GET {mastodon.prefix}/blocks`
 *
 * The signed-in account's blocked accounts as Mastodon account entities,
 * newest first, with `max_id`/`since_id`/`min_id` cursor paging.
 */
final class MastodonBlocksHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respondAccountList(
			$request,
			fn (int $limit, ?string $maxId, ?string $sinceId, ?string $minId): array
				=> $this->mastodon->blocks(
					(string) $request->userId,
					$limit,
					$maxId,
					$sinceId,
					$minId,
				),
		);
	}
}
