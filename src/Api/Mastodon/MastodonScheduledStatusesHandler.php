<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonRequestException;
use AlohaSocial\Core\Service\ScheduledPostService;
use AlohaSocial\Core\Service\ValidationException;

use function array_key_last;
use function trim;

/**
 * `GET {mastodon.prefix}/scheduled_statuses?limit=&max_id=&since_id=&min_id=`
 *
 * Newest first. The cursor is the schedule id: `max_id` continues older,
 * `since_id`/`min_id` (the same forward cursor) continue newer; the two
 * cannot be combined. An unknown or foreign cursor answers `404`, like
 * every other Mastodon account-scoped list, so it cannot probe another
 * account's schedules. A non-empty page carries the usual `Link` header.
 */
final class MastodonScheduledStatusesHandler extends MastodonScheduledHandler
{
	public function handle(Request $request): Response
	{
		$limit = $request->queryInt('limit', ScheduledPostService::DEFAULT_LIMIT, 1, ScheduledPostService::MAX_LIMIT);
		$maxId = $request->queryParam('max_id');
		$sinceId = $request->queryParam('since_id');
		$minId = $request->queryParam('min_id');

		$maxId = $maxId !== null && trim($maxId) !== '' ? trim($maxId) : null;
		$sinceId = $sinceId !== null && trim($sinceId) !== '' ? trim($sinceId) : null;
		$minId = $minId !== null && trim($minId) !== '' ? trim($minId) : null;

		if ($maxId !== null && ($sinceId !== null || $minId !== null)) {
			throw new HttpException(422, 'validation_failed', 'max_id and since_id/min_id cannot be combined.');
		}

		try {
			$rows = $this->scheduled->forAuthor(
				(string) $request->userId,
				$limit,
				$maxId,
				$sinceId ?? $minId,
			);
		} catch (ValidationException $exception) {
			throw new HttpException(404, 'not_found', 'Scheduled status cursor not found.');
		} catch (MastodonRequestException $exception) {
			throw new HttpException($exception->status, $exception->errorCode, $exception->getMessage());
		}

		$response = Response::json($this->presenter->presentMany($rows));
		if ($rows === []) {
			return $response;
		}

		return $response->withHeader('Link', $this->nextLink(
			$request,
			(string) $rows[array_key_last($rows)]->id,
			$limit,
		));
	}
}
