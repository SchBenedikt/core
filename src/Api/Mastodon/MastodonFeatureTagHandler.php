<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonRequestException;

/**
 * `POST {mastodon.prefix}/featured_tags`
 *
 * Pins a hashtag (`name`) to the signed-in account's profile and answers
 * with the `Tag` entity. Featuring one that is already featured answers the
 * existing entity.
 */
final class MastodonFeatureTagHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		return $this->respond(function () use ($request): array {
			$name = $request->payload()['name'] ?? null;
			if (!is_string($name) || trim($name) === '') {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'name must be a non-empty string.',
				);
			}

			return $this->mastodon->featureTag((string) $request->userId, $name);
		});
	}
}
