<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Support\Time;

/**
 * The read side of outbound interaction delivery diagnostics.
 *
 * The queue deletes a job when it completes and a dead letter is only
 * visible to its owner through the durable record, so this service is how a
 * host answers "where did my Like/Undo/Announce get to". It reports delivery
 * metadata only — the job id the retry route takes, the activity type and
 * id, the remote host and the sanitized last error. Payloads, inbox URLs
 * and signatures are stored for delivery but never leave this service.
 */
final class InteractionDeliveryService
{
	public const DEFAULT_LIMIT = 50;

	public const MAX_LIMIT = 200;

	public function __construct(
		private readonly InteractionDeliveryRepository $deliveries,
	) {
	}

	/**
	 * The account's own recorded interaction deliveries, most recently
	 * touched first, optionally narrowed to one outcome.
	 *
	 * @return list<array{
	 *     id: string,
	 *     type: string,
	 *     state: string,
	 *     attempts: int,
	 *     error: ?string,
	 *     host: string,
	 *     actor: string,
	 *     object: string,
	 *     activity: string,
	 *     created: string,
	 *     updated: string,
	 * }>
	 */
	public function list(string $userId, ?InteractionDeliveryState $state, int $limit): array
	{
		$entries = [];
		foreach ($this->deliveries->forSubject($userId, $state, $limit) as $delivery) {
			$entries[] = [
				'id' => $delivery->jobId,
				'type' => $delivery->activityType,
				'state' => $delivery->state->value,
				'attempts' => $delivery->attempts,
				'error' => $delivery->lastError,
				'host' => $delivery->host,
				'actor' => $delivery->actorId,
				'object' => $delivery->objectId,
				'activity' => $delivery->activityId,
				'created' => Time::format($delivery->createdAt),
				'updated' => Time::format($delivery->updatedAt),
			];
		}

		return $entries;
	}
}
