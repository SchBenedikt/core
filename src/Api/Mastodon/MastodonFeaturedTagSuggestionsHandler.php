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
 * `GET {mastodon.prefix}/featured_tags/suggestions`
 *
 * Hashtags the signed-in account posts with most that it has not featured,
 * as `Tag` entities, at most ten.
 */
final class MastodonFeaturedTagSuggestionsHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->featuredTagSuggestions(
			(string) $request->userId,
		));
	}
}
