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
 * `GET {mastodon.prefix}/endorsements`
 *
 * The accounts the signed-in account features, newest first, as Mastodon
 * account entities. `limit` defaults to 40 and is capped at 80.
 */
final class MastodonEndorsementsHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->endorsements(
			(string) $request->userId,
			$request->queryInt('limit', 40, 1, 80),
		));
	}
}
