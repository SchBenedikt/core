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
 * `DELETE {mastodon.prefix}/featured_tags/{id}`
 *
 * Unpins a hashtag and answers `{}`. `{id}` is the tag name, with or
 * without its `#`.
 */
final class MastodonUnfeatureTagHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respondEmptyObject(function () use ($request): void {
			$this->mastodon->unfeatureTag(
				(string) $request->userId,
				(string) $request->attribute('id', ''),
			);
		});
	}
}
