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
 * Runs one queued AT Protocol remote delete.
 *
 * Configuration problems and a hard-deleted local post are terminal and
 * logged. A missing account connection is NOT swallowed: the exception
 * propagates so the queue retries with backoff and dead-letters after the
 * attempt ceiling, from where an operator can retry it once the account is
 * connected again. Swallowing it would mark the job complete while the
 * remote record stays published and the publication row is retained for a
 * delete that will never run again. A PDS transport/refusal failure is
 * retried by the queue likewise. A retry after a lost success finds no
 * publication row or receives a 404 from the PDS, both of which are
 * idempotent success.
 */
final class AtprotoDeleteHandler implements JobHandler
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
		$accountDid = $job->payload['account_did'] ?? null;

		if (!is_string($userId) || $userId === '' || !is_string($postId) || $postId === ''
			|| ($accountDid !== null && (!is_string($accountDid) || preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $accountDid) !== 1))) {
			throw new InvalidAtprotoJobPayloadException(
				'An AT Protocol delete job needs "user_id" and "post_id".',
			);
		}

		try {
			$this->service->deleteRemote($userId, $postId, $accountDid);
		} catch (AtprotoNotConfiguredException $exception) {
			$this->logger->info('Skipped AT Protocol remote delete.', [
				'post_id' => $postId,
				'reason' => $exception->getMessage(),
			]);
		} catch (PostNotFoundException) {
			$this->logger->warning('Refused AT Protocol remote delete for a foreign post.', [
				'post_id' => $postId,
			]);
		}
	}
}
