<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;
use Psr\Log\LoggerInterface;

use function is_string;

/**
 * Runs one queued AT Protocol publication.
 *
 * Configuration problems and deterministic PDS refusals are terminal for
 * this job and are logged without retrying. A missing account connection
 * is NOT swallowed: the exception propagates so the queue retries with
 * backoff and dead-letters after the attempt ceiling, from where an
 * operator can retry it once the account is connected again. Swallowing
 * it would mark the job complete and silently lose a publication the
 * user later reconnects for. A PDS transport error likewise goes to the
 * queue backoff; the deterministic record key makes the retry an upsert.
 */
final class AtprotoPublishHandler implements JobHandler
{
	public function __construct(
		private readonly AtprotoPublishService $service,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Job $job): void
	{
		$userId = $job->payload['user_id'] ?? null;
		$postId = $job->payload['post_id'] ?? null;
		$update = $job->payload['update'] ?? false;
		$accountDid = $job->payload['account_did'] ?? null;

		if (!is_string($userId) || $userId === '' || !is_string($postId) || $postId === '' || !is_bool($update)
			|| ($accountDid !== null && (!is_string($accountDid) || preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $accountDid) !== 1))) {
			throw new InvalidAtprotoJobPayloadException(
				'An AT Protocol publication job needs "user_id" and "post_id".',
			);
		}

		try {
			$this->service->publish($userId, $postId, update: $update, accountDid: $accountDid);
		} catch (AtprotoPublishDisabledException
			| AtprotoNotConfiguredException
			| AtprotoPostRejectedException $exception
		) {
			$this->logger->info('Skipped AT Protocol publication.', [
				'post_id' => $postId,
				'reason' => $exception->getMessage(),
			]);
		} catch (PostNotFoundException) {
			$this->logger->info('Skipped AT Protocol publication because the local post is gone.', [
				'post_id' => $postId,
			]);
		}
	}
}
