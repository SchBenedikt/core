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
 * `POST {mastodon.prefix}/accounts/{id}/unblock`
 *
 * Removes the signed-in account's block of a local account or remote actor
 * and answers the resulting relationship. Unblocking an absent block is a
 * successful no-op, matching Mastodon's idempotent unblock.
 */
final class MastodonUnblockAccountHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(fn (): array => $this->mastodon->unblockAccount(
			(string) $request->userId,
			(string) $request->attribute('id', ''),
		));
	}
}
