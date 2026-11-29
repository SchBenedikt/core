<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;

use function array_key_exists;

/**
 * `PUT {mastodon.prefix}/accounts/update_credentials`
 *
 * Updates the signed-in account's public profile fields (`display_name`,
 * `note`, `avatar`, `header`) and answers the account entity, like Mastodon.
 * Unrecognised parameters are ignored rather than rejected, matching the
 * tolerant credential-update clients send.
 */
final class MastodonUpdateCredentialsHandler extends MastodonHandler
{
	private const FIELDS = ['display_name', 'note', 'avatar', 'header'];

	public function handle(Request $request): Response
	{
		$body = $request->payload();
		$fields = [];
		foreach (self::FIELDS as $name) {
			if (array_key_exists($name, $body)) {
				$fields[$name] = $body[$name];
			}
		}

		return $this->respond(fn (): array => $this->mastodon->updateCredentials(
			(string) $request->userId,
			$fields,
		));
	}
}
