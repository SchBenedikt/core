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
 * `POST {mastodon.prefix}/accounts/{id}/unpin`
 *
 * Stops featuring `{id}` and answers with the updated relationship. Unpinning
 * an account that was not featured is a successful no-op.
 */
final class MastodonUnpinAccountHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->unpinAccount(
			(string) $request->userId,
			(string) $request->attribute('id', ''),
		));
	}
}
