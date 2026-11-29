<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

use function array_map;
use function is_string;

/**
 * Delivery storage in SQL.
 *
 * Expiry is enforced on every write, like the tombstone store: a record
 * deletes rows older than the retention window before inserting, so the
 * table stays bounded without a separate cron. State transitions are
 * single-statement updates keyed by job id; a job that was never recorded
 * (another job type) simply matches no row.
 */
final class PdoPostDeliveryRepository implements PostDeliveryRepository
{
	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function record(PostDelivery $delivery): void
	{
		$cutoff = $delivery->createdAt->modify('-' . PostDeliveryRepository::RETENTION_SECONDS . ' seconds');

		$this->db->transaction(function (Connection $db) use ($delivery, $cutoff): void {
			$db->execute(
				'DELETE FROM ' . PostDeliverySchema::TABLE . ' WHERE updated_at < :cutoff',
				['cutoff' => Time::format($cutoff)],
			);

			try {
				// Record-once: a replayed enqueue keeps the winner's row.
				// ON CONFLICT also keeps a refused duplicate from poisoning the
				// transaction on PostgreSQL.
				$db->execute(
					'INSERT INTO ' . PostDeliverySchema::TABLE
					. ' (job_id, post_id, inbox, host, state, attempts, last_error, created_at, updated_at)'
					. ' VALUES (:job_id, :post_id, :inbox, :host, :state, :attempts, :last_error, :created_at, :updated_at)'
					. ' ON CONFLICT (job_id) DO NOTHING',
					$this->params($delivery),
				);
			} catch (Throwable $exception) {
				// SQLite and PostgreSQL accept ON CONFLICT; MySQL needs the
				// portable insert-if-absent form. On PostgreSQL a failed
				// statement poisons the transaction, so the probe only runs
				// where the driver tolerated the error — exactly where ON
				// CONFLICT failed to parse.
				try {
					$existing = $db->fetchValue(
						'SELECT 1 FROM ' . PostDeliverySchema::TABLE . ' WHERE job_id = :job_id',
						['job_id' => $delivery->jobId],
					);

					if ($existing === null) {
						try {
							$db->execute(
								'INSERT INTO ' . PostDeliverySchema::TABLE
								. ' (job_id, post_id, inbox, host, state, attempts, last_error, created_at, updated_at)'
								. ' VALUES (:job_id, :post_id, :inbox, :host, :state, :attempts, :last_error, :created_at, :updated_at)',
								$this->params($delivery),
							);
						} catch (Throwable $insertFailure) {
							// A concurrent writer won the race; its row stands.
							$existing = $db->fetchValue(
								'SELECT 1 FROM ' . PostDeliverySchema::TABLE . ' WHERE job_id = :job_id',
								['job_id' => $delivery->jobId],
							);

							if ($existing === null) {
								throw $insertFailure;
							}
						}
					}
				} catch (Throwable $fallbackFailure) {
					throw new DatabaseException(
						'The post delivery could not be stored.',
						0,
						$fallbackFailure,
					);
				}
			}
		});
	}

	public function findByJobId(string $jobId): ?PostDelivery
	{
		$row = $this->db->fetchOne(
			'SELECT job_id, post_id, inbox, host, state, attempts, last_error, created_at, updated_at'
			. ' FROM ' . PostDeliverySchema::TABLE . ' WHERE job_id = :job_id',
			['job_id' => $jobId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function forPost(string $postId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT job_id, post_id, inbox, host, state, attempts, last_error, created_at, updated_at'
			. ' FROM ' . PostDeliverySchema::TABLE
			. ' WHERE post_id = :post_id ORDER BY created_at ASC, job_id ASC',
			['post_id' => $postId],
		);

		return array_map(fn (array $row): PostDelivery => $this->hydrate($row), $rows);
	}

	public function markSending(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$this->transition($jobId, PostDeliveryState::Sending->value, $attempts, null, $at);
	}

	public function markDelivered(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$this->transition($jobId, PostDeliveryState::Delivered->value, $attempts, null, $at);
	}

	public function markFailing(string $jobId, int $attempts, ?string $error, DateTimeImmutable $at): void
	{
		$this->transition($jobId, PostDeliveryState::Failing->value, $attempts, $error, $at);
	}

	public function markAbandoned(string $jobId, ?string $error, DateTimeImmutable $at): void
	{
		$this->transition($jobId, PostDeliveryState::Abandoned->value, null, $error, $at);
	}

	public function markWaiting(string $jobId, DateTimeImmutable $at): void
	{
		$this->db->execute(
			'UPDATE ' . PostDeliverySchema::TABLE
			. ' SET state = :state, attempts = 0, last_error = NULL, updated_at = :updated_at'
			. ' WHERE job_id = :job_id',
			[
				'state' => PostDeliveryState::Waiting->value,
				'updated_at' => Time::format($at),
				'job_id' => $jobId,
			],
		);
	}

	private function transition(
		string $jobId,
		string $state,
		?int $attempts,
		?string $error,
		DateTimeImmutable $at,
	): void {
		// last_error is only overwritten when the caller reports one: a later
		// successful transition must not erase why earlier attempts failed,
		// and a state without an error must not blank a recorded reason.
		$this->db->execute(
			'UPDATE ' . PostDeliverySchema::TABLE
			. ' SET state = :state,'
			. ' attempts = COALESCE(:attempts, attempts),'
			. ' last_error = COALESCE(:last_error, last_error),'
			. ' updated_at = :updated_at'
			. ' WHERE job_id = :job_id',
			[
				'state' => $state,
				'attempts' => $attempts,
				'last_error' => $error,
				'updated_at' => Time::format($at),
				'job_id' => $jobId,
			],
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function params(PostDelivery $delivery): array
	{
		return [
			'job_id' => $delivery->jobId,
			'post_id' => $delivery->postId,
			'inbox' => $delivery->inbox,
			'host' => $delivery->host,
			'state' => $delivery->state->value,
			'attempts' => $delivery->attempts,
			'last_error' => $delivery->lastError,
			'created_at' => Time::format($delivery->createdAt),
			'updated_at' => Time::format($delivery->updatedAt),
		];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): PostDelivery
	{
		return new PostDelivery(
			jobId: (string) $row['job_id'],
			postId: (string) $row['post_id'],
			inbox: (string) $row['inbox'],
			host: (string) $row['host'],
			state: PostDeliveryState::from((string) $row['state']),
			attempts: (int) $row['attempts'],
			lastError: is_string($row['last_error'] ?? null) ? (string) $row['last_error'] : null,
			createdAt: Time::parse((string) $row['created_at']),
			updatedAt: Time::parse((string) $row['updated_at']),
		);
	}
}
