<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Federation\InteractionDeliveryService;

/**
 * `GET /api/v1/federation/deliveries`
 *
 * Where the signed-in account's outbound interaction deliveries — Likes,
 * EmojiReacts, Announces and their Undos to remote actors — got to, read
 * from the durable delivery record rather than the live queue, so a
 * completed delivery still reports and a dead letter stays visible.
 *
 * Only the caller's own rows are listed; there is no id to guess because
 * the subject comes from the session. `?state=` narrows to one outcome and
 * `?limit=` bounds the page; both degrade the way other list routes do —
 * an unknown state is a 422, an odd limit falls back to the default.
 */
final class InteractionDeliveriesHandler implements Handler
{
	public function __construct(
		private readonly InteractionDeliveryService $deliveries,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$state = null;
		$rawState = $request->queryParam('state');
		if ($rawState !== null) {
			$state = InteractionDeliveryState::tryFrom($rawState);
			if ($state === null) {
				throw HttpException::validationFailed([
					'state' => 'Use one of: waiting, sending, failing, delivered, abandoned, dropped.',
				]);
			}
		}

		$limit = $request->queryInt('limit', InteractionDeliveryService::DEFAULT_LIMIT, 1, InteractionDeliveryService::MAX_LIMIT);

		return Response::json([
			'deliveries' => $this->deliveries->list($userId, $state, $limit),
		]);
	}
}
