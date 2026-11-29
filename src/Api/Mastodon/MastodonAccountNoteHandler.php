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
 * `POST {mastodon.prefix}/accounts/{id}/note`
 *
 * Sets the signed-in account's private note about `{id}` (`comment`) and
 * answers with the updated relationship. The note is owner-scoped and never
 * federated; an empty comment clears it.
 */
final class MastodonAccountNoteHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(function () use ($request): array {
			$comment = $request->payload()['comment'] ?? null;

			return $this->mastodon->setAccountNote(
				(string) $request->userId,
				(string) $request->attribute('id', ''),
				$comment,
			);
		});
	}
}
