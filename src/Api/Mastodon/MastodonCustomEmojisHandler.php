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
 * `GET {mastodon.prefix}/custom_emojis`
 *
 * Mastodon's picker endpoint. Returns the whole catalog with each entry's
 * `visible_in_picker` flag; the separate `instance/custom_emojis` route
 * shares the same implementation.
 */
final class MastodonCustomEmojisHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->customEmojis());
	}
}
