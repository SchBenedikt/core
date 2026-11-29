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
 * `GET {mastodon.prefix}/accounts/{id}/featured_tags`
 *
 * Somebody's featured tags. Public, as the profile they are drawn on is.
 */
final class MastodonAccountFeaturedTagsHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->accountFeaturedTags(
			(string) $request->attribute('id', ''),
			$request->userId === null ? null : (string) $request->userId,
		));
	}
}
