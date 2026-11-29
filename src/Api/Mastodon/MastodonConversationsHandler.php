<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonService;

/**
 * `GET {mastodon.prefix}/conversations`
 *
 * Mastodon `Conversation` entities, newest message first. The `Link` cursor
 * is a message id, matching the contract clients page with.
 */
final class MastodonConversationsHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		$limit = $this->mastodon->clamp($request->queryInt(
			'limit',
			MastodonService::DEFAULT_LIMIT,
			1,
			MastodonService::MAX_LIMIT,
		));

		$page = null;
		$response = $this->respond(function () use (&$page, $request, $limit): array {
			$page = $this->mastodon->conversations(
				(string) $request->userId,
				$limit,
				$request->queryParam('max_id'),
				$request->queryParam('since_id'),
				$request->queryParam('min_id'),
			);

			return $page['conversations'];
		});

		if ($page === null || $page['next_max_id'] === null) {
			return $response;
		}

		return $response->withHeader('Link', $this->nextLink(
			$request,
			(string) $page['next_max_id'],
			$limit,
		));
	}
}
