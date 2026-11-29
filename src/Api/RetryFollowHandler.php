<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Service\Federation\DeliveryFailedException;
use AlohaSocial\Core\Service\Federation\DeliveryRejectedException;
use AlohaSocial\Core\Service\FollowRetryNotAllowedException;
use AlohaSocial\Core\Service\FollowingNotConfiguredException;
use AlohaSocial\Core\Service\FollowingService;

/**
 * `POST /api/v1/following/{id}/retry`
 *
 * Queues the same logical Follow again after its delivery was abandoned.
 * The rebuilt activity carries the identical id, so a Follow that reached
 * the peer despite the recorded failure is deduplicated there, and a late
 * Accept/Reject still matches the stored activity id.
 *
 * An id of another account is answered with 404 rather than 403, matching
 * the unfollow route: the id alone must not reveal that another account
 * follows this actor. An edge that is not retryable answers 409 with the
 * reason, so the client can show why nothing was queued.
 */
final class RetryFollowHandler implements Handler
{
	public function __construct(
		private readonly FollowingService $following,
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
			throw HttpException::notFound('Followed actor not found.');
		}

		try {
			$result = $this->following->retryFollow($userId, $id);
		} catch (FollowRetryNotAllowedException $exception) {
			throw new HttpException(409, 'follow_not_retryable', $exception->getMessage());
		} catch (FollowingNotConfiguredException $exception) {
			throw new HttpException(503, 'federation_not_configured', $exception->getMessage());
		} catch (DeliveryFailedException|DeliveryRejectedException|HttpClientException) {
			throw new HttpException(
				502,
				'delivery_failed',
				'The remote inbox did not accept the Follow.',
			);
		} catch (ConfigurationException) {
			throw new HttpException(
				503,
				'instance_not_configured',
				'The instance URL is not configured.',
			);
		}

		if ($result === null) {
			throw HttpException::notFound('Followed actor not found.');
		}

		return Response::json(['following' => $result->followed->toArray()]);
	}
}
