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
 * `POST {mastodon.prefix}/accounts/{id}/pin`
 *
 * Features `{id}` on the signed-in account's profile and answers with the
 * updated relationship whose `endorsed` is now true. The target must be an
 * account the viewer follows with an accepted edge.
 */
final class MastodonPinAccountHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->pinAccount(
			(string) $request->userId,
			(string) $request->attribute('id', ''),
		));
	}
}
