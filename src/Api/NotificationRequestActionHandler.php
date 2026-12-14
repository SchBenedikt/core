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
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Service\Notification\NotificationRequestNotFoundException;
use AlohaSocial\Core\Service\NotificationService;


/**
 * `POST /notifications/requests/{id}/accept`
 * `POST /notifications/requests/{id}/dismiss`
 * `DELETE /notifications/requests/{id}`
 *
 * All three are scoped by the request id, which belongs to one recipient. A
 * foreign id answers 404 exactly like a missing one.
 */
final class NotificationRequestActionHandler implements Handler
{
	public function __construct(
		private readonly NotificationService $notifications,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$id = (string) $request->attribute('id', '');
		if ($id === '') {
			throw HttpException::notFound('Notification request not found.');
		}

		try {
			// Dispatch is by bound route name; an unbound or unknown name
			// is a 404 instead of silently treating it as a dismissal.
			return match ($request->routeName()) {
				'notifications.requests.revoke' => $this->revoke($userId, $id),
				'notifications.requests.accept' => Response::json($this->notifications->acceptSender($userId, $id)),
				'notifications.requests.dismiss' => Response::json($this->notifications->dismissSender($userId, $id)),
				default => throw HttpException::notFound('Notification request not found.'),
			};
		} catch (NotificationRequestNotFoundException) {
			throw HttpException::notFound('Notification request not found.');
		} catch (DatabaseException) {
			throw new HttpException(503, 'notifications_unavailable', 'Notification storage is not available.');
		}
	}
	private function revoke(string $userId, string $id): Response
	{
		$this->notifications->revokeSender($userId, $id);

		return Response::json(['revoked' => true]);
	}
}
