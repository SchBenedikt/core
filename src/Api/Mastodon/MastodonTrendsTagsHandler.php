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

/**
 * `GET {mastodon.prefix}/trends/tags`
 *
 * Top hashtags over a bounded recent window with per-day history, the
 * Mastodon `Trend` entity shape.
 */
final class MastodonTrendsTagsHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->trendsTags(
			$this->mastodon->clamp($request->queryInt(
				'limit',
				MastodonService::DEFAULT_LIMIT,
				1,
				100,
			)),
		));
	}
}
