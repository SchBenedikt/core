<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\LocalAccountService;
use AlohaSocial\Core\Service\ValidationException;

use function array_slice;
use function count;

/**
 * `GET /api/v1/notifications?limit=&before=`
 *
 * One page of the caller's notifications, newest first, plus the current
 * unread count. The cursor is a notification id owned by the caller, so a
 * page cannot probe another account's events.
 *
 * Keyword rules run here too: a hidden notification is removed and a warned
 * one carries its `filtered` evidence. A page is filled past hidden rows
 * within a bounded scan budget and reports `has_more`/`next_before` from
 * the scan, so a short or empty filtered page never ends pagination early.
 * The unread count is the globally filtered count, identical to the one the
 * unread-count endpoint returns (see {@see NotificationFilter}).
 */
final class NotificationsHandler implements Handler
{
	private readonly NotificationFilter $filter;

	public function __construct(
		private readonly LocalAccountService $accounts,
		?FilterService $filters = null,
		?PostRepository $posts = null,
	) {
		$this->filter = new NotificationFilter($accounts, $filters, $posts);
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$limit = $request->queryInt(
			'limit',
			LocalAccountService::DEFAULT_NOTIFICATION_LIMIT,
			1,
			LocalAccountService::MAX_NOTIFICATION_LIMIT,
		);
		$before = $request->queryParam('before');
		$beforeId = $request->queryParam('before_id');

		try {
			$cursor = $before ?? $beforeId;
			$page = $this->filter->page($userId, $limit, $cursor);
			$unreadCount = $this->filter->unreadCount($userId);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		} catch (DatabaseException) {
			throw new HttpException(503, 'notifications_unavailable', 'Notification storage is not available.');
		}

		return Response::json([
			'notifications' => array_slice($page['notifications'], 0, $limit),
			'unread_count' => $unreadCount,
			'has_more' => $page['has_more'],
			'next_before' => $page['next_before'],
			'next_before_id' => $page['next_before_id'],
			'scanned' => $page['scanned'],
			'count' => count($page['notifications']),
		]);
	}
}
