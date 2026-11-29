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
 * `POST {mastodon.prefix}/accounts/{id}/block`
 *
 * Blocks a local account or a remote actor for the signed-in account and
 * answers the resulting relationship, like Mastodon. The block is
 * idempotent: repeating the call returns the same relationship.
 */
final class MastodonBlockAccountHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->blockAccount(
			(string) $request->userId,
			(string) $request->attribute('id', ''),
		));
	}
}
