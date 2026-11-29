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
 * `DELETE {mastodon.prefix}/conversations/{id}`
 *
 * Removes the thread from the account's list and answers `{}`. No message is
 * deleted; a later reply brings the conversation back.
 */
final class MastodonDeleteConversationHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respondEmptyObject(function () use ($request): void {
			$this->mastodon->deleteConversation(
				(string) $request->userId,
				(string) $request->attribute('id', ''),
			);
		});
	}
}
