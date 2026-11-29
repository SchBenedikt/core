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

use function max;

/**
 * The interaction-delivery store in SQL.
 *
 * `dropped` is terminal like `abandoned`, but deliberate: the dispatch-time
 * policy check writes it and the worker's later completion event must not
 * overwrite it, so {@see markDelivered()} and {@see markAbandoned()} skip a
 * dropped row in SQL rather than relying on call order.
 */
final class PdoInteractionDeliveryRepository implements InteractionDeliveryRepository
{
	private const COLUMNS = 'job_id, subject_id, actor_id, object_id, activity_id,'
		. ' activity_type, inbox, host, state, attempts, last_error, created_at, updated_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function record(InteractionDelivery $delivery): void
	{
		$cutoff = $delivery->createdAt->modify('-' . InteractionDeliveryRepository::RETENTION_SECONDS . ' seconds');

		$this->db->transaction(function (Connection $db) use ($delivery, $cutoff): void {
			$db->execute(
				'DELETE FROM ' . InteractionDeliverySchema::TABLE . ' WHERE updated_at < :cutoff',
				['cutoff' => Time::format($cutoff)],
			);

			try {
				// Record-once: a replayed enqueue keeps the winner's row.
				// ON CONFLICT also keeps a refused duplicate from poisoning the
				// transaction on PostgreSQL.
				$db->execute(
					'INSERT INTO ' . InteractionDeliverySchema::TABLE
					. ' (' . self::COLUMNS . ')'
					. ' VALUES (:job_id, :subject_id, :actor_id, :object_id, :activity_id,'
					. ' :activity_type, :inbox, :host, :state, :attempts, :last_error,'
					. ' :created_at, :updated_at)'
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
						'SELECT 1 FROM ' . InteractionDeliverySchema::TABLE . ' WHERE job_id = :job_id',
						['job_id' => $delivery->jobId],
					);

					if ($existing === null) {
						try {
							$db->execute(
								'INSERT INTO ' . InteractionDeliverySchema::TABLE
								. ' (' . self::COLUMNS . ')'
								. ' VALUES (:job_id, :subject_id, :actor_id, :object_id, :activity_id,'
								. ' :activity_type, :inbox, :host, :state, :attempts, :last_error,'
								. ' :created_at, :updated_at)',
								$this->params($delivery),
							);
						} catch (Throwable $insertFailure) {
							// A concurrent writer won the race; its row stands.
							$existing = $db->fetchValue(
								'SELECT 1 FROM ' . InteractionDeliverySchema::TABLE . ' WHERE job_id = :job_id',
								['job_id' => $delivery->jobId],
							);

							if ($existing === null) {
								throw $insertFailure;
							}
						}
					}
				} catch (Throwable $fallbackFailure) {
					throw new DatabaseException(
						'The interaction delivery could not be stored.',
						0,
						$fallbackFailure,
					);
				}
			}
		});
	}

	public function findByJobId(string $jobId): ?InteractionDelivery
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS
			. ' FROM ' . InteractionDeliverySchema::TABLE . ' WHERE job_id = :job_id',
			['job_id' => $jobId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function forSubject(string $subjectId, ?InteractionDeliveryState $state, int $limit): array
	{
		$sql = 'SELECT ' . self::COLUMNS
			. ' FROM ' . InteractionDeliverySchema::TABLE
			. ' WHERE subject_id = :subject_id';
		$params = ['subject_id' => $subjectId];

		if ($state !== null) {
			$sql .= ' AND state = :state';
			$params['state'] = $state->value;
		}

		$sql .= ' ORDER BY updated_at DESC, created_at DESC, job_id ASC LIMIT ' . max(1, $limit);

		$deliveries = [];
		foreach ($this->db->fetchAll($sql, $params) as $row) {
			$deliveries[] = $this->hydrate($row);
		}

		return $deliveries;
	}

	public function markSending(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$this->transitionNotDropped($jobId, InteractionDeliveryState::Sending->value, $attempts, null, $at);
	}

	public function markDelivered(string $jobId, int $attempts, DateTimeImmutable $at): void
	{
		$this->transitionNotDropped($jobId, InteractionDeliveryState::Delivered->value, $attempts, null, $at);
	}

	public function markFailing(string $jobId, int $attempts, ?string $error, DateTimeImmutable $at): void
	{
		$this->transitionNotDropped($jobId, InteractionDeliveryState::Failing->value, $attempts, $error, $at);
	}

	public function markAbandoned(string $jobId, ?string $error, DateTimeImmutable $at): void
	{
		$this->transitionNotDropped($jobId, InteractionDeliveryState::Abandoned->value, null, $error, $at);
	}

	public function markDropped(string $jobId, string $reason, DateTimeImmutable $at): void
	{
		$this->transition($jobId, InteractionDeliveryState::Dropped->value, null, $reason, $at);
	}

	public function markWaiting(string $jobId, DateTimeImmutable $at): void
	{
		$this->db->execute(
			'UPDATE ' . InteractionDeliverySchema::TABLE
			. ' SET state = :state, attempts = 0, last_error = NULL, updated_at = :updated_at'
			. ' WHERE job_id = :job_id AND state != :dropped',
			[
				'state' => InteractionDeliveryState::Waiting->value,
				'dropped' => InteractionDeliveryState::Dropped->value,
				'updated_at' => Time::format($at),
				'job_id' => $jobId,
			],
		);
	}

	private function transitionNotDropped(
		string $jobId,
		string $state,
		?int $attempts,
		?string $error,
		DateTimeImmutable $at,
	): void {
		$this->db->execute(
			'UPDATE ' . InteractionDeliverySchema::TABLE
			. ' SET state = :state,'
			. ' attempts = COALESCE(:attempts, attempts),'
			. ' last_error = COALESCE(:last_error, last_error),'
			. ' updated_at = :updated_at'
			. ' WHERE job_id = :job_id AND state != :dropped',
			[
				'state' => $state,
				'dropped' => InteractionDeliveryState::Dropped->value,
				'attempts' => $attempts,
				'last_error' => $error,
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
			'UPDATE ' . InteractionDeliverySchema::TABLE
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
	private function params(InteractionDelivery $delivery): array
	{
		return [
			'job_id' => $delivery->jobId,
			'subject_id' => $delivery->subjectId,
			'actor_id' => $delivery->actorId,
			'object_id' => $delivery->objectId,
			'activity_id' => $delivery->activityId,
			'activity_type' => $delivery->activityType,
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
	private function hydrate(array $row): InteractionDelivery
	{
		return new InteractionDelivery(
			jobId: (string) $row['job_id'],
			subjectId: (string) $row['subject_id'],
			actorId: (string) $row['actor_id'],
			objectId: (string) $row['object_id'],
			activityId: (string) $row['activity_id'],
			activityType: (string) $row['activity_type'],
			inbox: (string) $row['inbox'],
			host: (string) $row['host'],
			state: InteractionDeliveryState::from((string) $row['state']),
			attempts: (int) $row['attempts'],
			lastError: is_string($row['last_error'] ?? null) ? (string) $row['last_error'] : null,
			createdAt: Time::parse((string) $row['created_at']),
			updatedAt: Time::parse((string) $row['updated_at']),
		);
	}
}
