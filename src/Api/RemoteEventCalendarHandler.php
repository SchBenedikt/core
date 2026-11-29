<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Federation\RemoteEventCalendarService;
use AlohaSocial\Core\Service\Federation\RemoteEventException;

/**
 * `GET /api/v1/remote-posts/{id}/calendar`
 *
 * Downloads the stored remote Event as an iCalendar file — the portable
 * export both hosts serve identically. `id` is the remote object id and
 * therefore a URL; clients percent-encode it as one path segment. Public
 * and unlisted events download for guests too; anything the viewer may not
 * read answers 404 like the detail route.
 */
final class RemoteEventCalendarHandler implements Handler
{
	public function __construct(
		private readonly ?RemoteEventCalendarService $events,
	) {
	}

	public function handle(Request $request): Response
	{
		if ($this->events === null) {
			throw new HttpException(
				503,
				'calendar_not_configured',
				'Remote event export is not configured on this instance.',
			);
		}

		try {
			$ics = $this->events->calendar(
				(string) $request->attribute('id', ''),
				$request->userId,
			);
		} catch (RemoteEventException $exception) {
			throw match ($exception->reason) {
				'remote_post_not_found', 'event_not_exportable' => HttpException::notFound(
					$exception->getMessage(),
				),
				default => new HttpException(503, $exception->reason, $exception->getMessage()),
			};
		}

		return Response::text($ics, 200, [
			'Content-Type' => 'text/calendar; charset=utf-8',
			'Content-Disposition' => 'attachment; filename="event.ics"',
		]);
	}
}
