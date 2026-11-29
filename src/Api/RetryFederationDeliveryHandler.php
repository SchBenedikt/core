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
use AlohaSocial\Core\Service\DeliveryRetryNotAllowedException;
use AlohaSocial\Core\Service\Federation\FederationDeliveryRetryService;

/**
 * `POST /api/v1/federation/deliveries/{id}/retry`
 *
 * Revives one dead-lettered federation delivery — a post, reply, Like,
 * Undo or Announce whose job exhausted its retries or hit a terminal
 * refusal — by putting the same job row back on the queue. The activity id
 * is unchanged, so a peer that received the activity despite the recorded
 * failure deduplicates the retry.
 *
 * An unknown id and another account's delivery both answer 404: the id
 * alone must not reveal that a delivery exists. A delivery that exists but
 * no longer qualifies — a superseded follow edge, a job that is not a
 * federation delivery — answers 409 with the reason.
 */
final class RetryFederationDeliveryHandler implements Handler
{
	public function __construct(
		private readonly FederationDeliveryRetryService $deliveries,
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
			throw HttpException::notFound('Delivery not found.');
		}

		try {
			$job = $this->deliveries->retry($userId, $id);
		} catch (DeliveryRetryNotAllowedException $exception) {
			// The service only throws for a delivery the caller owns, so
			// this 409 never confirms another account's id; everything
			// else — unknown, foreign or not a delivery — is a 404.
			throw new HttpException(409, 'delivery_not_retryable', $exception->getMessage());
		}

		if ($job === null) {
			throw HttpException::notFound('Delivery not found.');
		}

		return Response::json(['delivery' => [
			'id' => $job->id,
			'type' => $job->type,
			'attempts' => $job->attempts,
		]]);
	}
}
