<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use JsonException;
use Throwable;
use UnexpectedValueException;

use function get_class;
use function is_array;
use function is_string;
use function parse_url;
use function preg_replace;
use function preg_replace_callback;
use function strtolower;
use function substr;

/**
 * The durable job queue in SQL.
 *
 * A reservation is a conditional update inside a transaction, not a
 * select-then-trust: two workers that see the same row can both try, but only
 * one update affects a row. A reservation older than the TTL is recoverable,
 * so a worker that crashes between reserve and complete does not strand the
 * job forever.
 *
 * Retry and dead-letter rules match {@see InMemoryJobQueue}; the constants are
 * reused so the two implementations cannot silently diverge.
 */
final class PdoJobQueue implements ImportableJobQueue, LeaseRenewableJobQueue
{
	/**
	 * A reservation older than this is considered abandoned by a crashed
	 * worker and may be taken again.
	 */
	public const RESERVATION_SECONDS = InMemoryJobQueue::RESERVATION_SECONDS;

	public const MAX_ATTEMPTS = InMemoryJobQueue::MAX_ATTEMPTS;

	public const BASE_BACKOFF_SECONDS = InMemoryJobQueue::BASE_BACKOFF_SECONDS;

	public const MAX_BACKOFF_SECONDS = InMemoryJobQueue::MAX_BACKOFF_SECONDS;

	public function __construct(
		private readonly Connection $db,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
	) {
	}

	public function push(
		string $type,
		array $payload,
		?DateTimeImmutable $availableAt = null,
		?JobSubject $subject = null,
	): Job {
		if (trim($type) === '') {
			throw new InvalidJobException(JobFailureCode::INVALID_TYPE, 'A job needs a type.');
		}

		$job = new Job(
			$this->ids->generate(),
			$type,
			$payload,
			Time::toSecondPrecision($availableAt ?? $this->clock->now()),
			0,
			$subject,
		);

		$this->db->execute(
			'INSERT INTO ' . JobSchema::TABLE
			. ' (id, type, payload, available_at, attempts, reserved_at, dead_at, subject_type, subject_id, subject_ref)'
			. ' VALUES (:id, :type, :payload, :available_at, 0, NULL, NULL, :subject_type, :subject_id, :subject_ref)',
			[
				'id' => $job->id,
				'type' => $job->type,
				'payload' => json_encode($job->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
				'available_at' => Time::format($job->availableAt),
				'subject_type' => $subject?->type,
				'subject_id' => $subject?->id,
				'subject_ref' => $subject?->ref,
			],
		);

		return $job;
	}

	public function pushImported(Job $job, ?DateTimeImmutable $deadAt = null): bool
	{
		if (trim($job->type) === '') {
			throw new InvalidJobException(JobFailureCode::INVALID_TYPE, 'A job needs a type.');
		}

		return $this->db->transaction(function (Connection $db) use ($job, $deadAt): bool {
			$existing = $db->fetchValue(
				'SELECT id FROM ' . JobSchema::TABLE . ' WHERE id = :id',
				['id' => $job->id],
			);
			if ($existing !== null) {
				return false;
			}

			$db->execute(
				'INSERT INTO ' . JobSchema::TABLE
				. ' (id, type, payload, available_at, attempts, reserved_at, dead_at, subject_type, subject_id, subject_ref)'
				. ' VALUES (:id, :type, :payload, :available_at, :attempts, NULL, :dead_at, :subject_type, :subject_id, :subject_ref)',
				[
					'id' => $job->id,
					'type' => $job->type,
					'payload' => json_encode($job->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
					'available_at' => Time::format($job->availableAt),
					'attempts' => $job->attempts,
					'dead_at' => $deadAt === null ? null : Time::format($deadAt),
					'subject_type' => $job->subject?->type,
					'subject_id' => $job->subject?->id,
					'subject_ref' => $job->subject?->ref,
				],
			);

			return true;
		});
	}

	public function jobsForExport(): array
	{
		$rows = $this->db->fetchAll(
			'SELECT id, type, payload, available_at, attempts, reserved_at, dead_at, subject_type, subject_id, subject_ref FROM ' . JobSchema::TABLE
			. ' ORDER BY available_at ASC, id ASC',
		);
		$jobs = [];
		foreach ($rows as $row) {
			$jobs[] = [
				'job' => $this->hydrate($row),
				'deadAt' => ($row['dead_at'] ?? null) === null ? null : Time::parse((string) $row['dead_at']),
			];
		}

		return $jobs;
	}

	public function reserve(int $limit, DateTimeImmutable $now): array
	{
		if ($limit < 1) {
			return [];
		}

		$now = Time::toSecondPrecision($now);
		$staleBefore = Time::toSecondPrecision(
			$now->modify('-' . self::RESERVATION_SECONDS . ' seconds'),
		);

		return $this->db->transaction(function (Connection $db) use ($limit, $now, $staleBefore): array {
			$rows = $db->fetchAll(
				'SELECT id, type, payload, available_at, attempts, reserved_at, subject_type, subject_id, subject_ref FROM ' . JobSchema::TABLE
				. ' WHERE dead_at IS NULL'
				. ' AND available_at <= :now'
				. ' AND (reserved_at IS NULL OR reserved_at <= :stale)'
				. ' ORDER BY available_at ASC, id ASC'
				. ' LIMIT ' . max(1, $limit),
				[
					'now' => Time::format($now),
					'stale' => Time::format($staleBefore),
				],
			);

			$jobs = [];
			foreach ($rows as $row) {
				$claimed = $db->execute(
					'UPDATE ' . JobSchema::TABLE
					. ' SET reserved_at = :now'
					. ' WHERE id = :id AND dead_at IS NULL'
					. ' AND (reserved_at IS NULL OR reserved_at <= :stale)',
					[
						'id' => (string) $row['id'],
						'now' => Time::format($now),
						'stale' => Time::format($staleBefore),
					],
				);

				// A concurrent worker won the row between our select and
				// update. It is not ours to return.
				if ($claimed === 1) {
					$jobs[] = $this->hydrate($row, $now);
				}
			}

			return $jobs;
		});
	}

	public function renew(Job $job, DateTimeImmutable $now): ?Job
	{
		if ($job->reservedAt === null) {
			return null;
		}

		$now = Time::toSecondPrecision($now);

		// Conditional on the reservation instant the caller carries: only
		// the worker that still owns the lease can extend it. A row that
		// was reclaimed after the TTL, completed or dead-lettered by its
		// new owner affects no row here.
		$renewed = $this->db->execute(
			'UPDATE ' . JobSchema::TABLE
			. ' SET reserved_at = :now'
			. ' WHERE id = :id AND dead_at IS NULL AND reserved_at = :expected',
			[
				'id' => $job->id,
				'now' => Time::format($now),
				'expected' => Time::format(Time::toSecondPrecision($job->reservedAt)),
			],
		);

		if ($renewed !== 1) {
			return null;
		}

		return new Job(
			id: $job->id,
			type: $job->type,
			payload: $job->payload,
			availableAt: $job->availableAt,
			attempts: $job->attempts,
			subject: $job->subject,
			reservedAt: $now,
		);
	}

	public function cancelBySubject(JobSubject $subject): int
	{
		return $this->db->execute(
			'DELETE FROM ' . JobSchema::TABLE
			. ' WHERE subject_type = :type AND subject_id = :id AND dead_at IS NULL',
			['type' => $subject->type, 'id' => $subject->id],
		);
	}

	public function complete(Job $job): void
	{
		$sql = 'DELETE FROM ' . JobSchema::TABLE
			. ' WHERE id = :id AND reserved_at IS NOT NULL';
		$params = ['id' => $job->id];

		// Fencing: a copy whose lease was reclaimed by another worker must
		// not delete the new owner's reservation. Legacy copies without a
		// reservation instant keep the unfenced behaviour.
		if ($job->reservedAt !== null) {
			$sql .= ' AND reserved_at = :expected';
			$params['expected'] = Time::format(Time::toSecondPrecision($job->reservedAt));
		}

		$this->db->execute($sql, $params);
	}

	public function deadLetter(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		$sql = 'UPDATE ' . JobSchema::TABLE
			. ' SET attempts = :attempts, reserved_at = NULL, dead_at = :now,'
			. ' last_error = :last_error'
			. ' WHERE id = :id AND reserved_at IS NOT NULL AND dead_at IS NULL';
		$params = [
			'id' => $job->id,
			'attempts' => $job->attempts + 1,
			'now' => Time::format($now),
			'last_error' => self::errorLabel($error),
		];

		if ($job->reservedAt !== null) {
			$sql .= ' AND reserved_at = :expected';
			$params['expected'] = Time::format(Time::toSecondPrecision($job->reservedAt));
		}

		$this->db->execute($sql, $params);
	}

	public function fail(Job $job, Throwable $error, DateTimeImmutable $now): void
	{
		$attempts = $job->attempts + 1;

		// Fencing, mirroring complete()/deadLetter(): a copy whose lease
		// was reclaimed by another worker must not reschedule or
		// dead-letter the new owner's reservation. Legacy copies without
		// a reservation instant keep the unfenced behaviour.
		$fence = '';
		$condition = ['id' => $job->id];
		if ($job->reservedAt !== null) {
			$fence = ' AND reserved_at = :expected';
			$condition['expected'] = Time::format(Time::toSecondPrecision($job->reservedAt));
		}

		if ($attempts >= self::MAX_ATTEMPTS) {
			$this->db->execute(
				'UPDATE ' . JobSchema::TABLE
				. ' SET attempts = :attempts, reserved_at = NULL, dead_at = :now,'
				. ' last_error = :last_error'
				. ' WHERE id = :id' . $fence,
				$condition + [
					'attempts' => $attempts,
					'now' => Time::format($now),
					'last_error' => self::errorLabel($error),
				],
			);

			return;
		}

		$delay = JobBackoff::delay($attempts, $error);
		$availableAt = Time::toSecondPrecision($now->modify('+' . $delay . ' seconds'));

		$this->db->execute(
			'UPDATE ' . JobSchema::TABLE
			. ' SET attempts = :attempts, available_at = :available_at,'
			. ' reserved_at = NULL, dead_at = NULL, last_error = :last_error'
			. ' WHERE id = :id' . $fence,
			$condition + [
				'attempts' => $attempts,
				'available_at' => Time::format($availableAt),
				'last_error' => self::errorLabel($error),
			],
		);
	}

	public function findDeadLettered(string $jobId): ?Job
	{
		$row = $this->db->fetchOne(
			'SELECT id, type, payload, available_at, attempts, subject_type, subject_id, subject_ref'
			. ' FROM ' . JobSchema::TABLE
			. ' WHERE id = :id AND dead_at IS NOT NULL',
			['id' => $jobId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function retryDeadLetter(string $jobId, string $retriedBy, DateTimeImmutable $now): ?Job
	{
		$now = Time::toSecondPrecision($now);

		$revived = $this->db->execute(
			'UPDATE ' . JobSchema::TABLE
			. ' SET attempts = 0, available_at = :now, reserved_at = NULL, dead_at = NULL,'
			. ' last_error = NULL, retried_at = :now, retried_by = :retried_by'
			. ' WHERE id = :id AND dead_at IS NOT NULL',
			[
				'id' => $jobId,
				'now' => Time::format($now),
				'retried_by' => $retriedBy,
			],
		);

		if ($revived !== 1) {
			return null;
		}

		$row = $this->db->fetchOne(
			'SELECT id, type, payload, available_at, attempts, subject_type, subject_id, subject_ref'
			. ' FROM ' . JobSchema::TABLE . ' WHERE id = :id',
			['id' => $jobId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function pendingCount(): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . JobSchema::TABLE
			. ' WHERE dead_at IS NULL AND reserved_at IS NULL',
		);
	}

	public function deadLetterCount(): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . JobSchema::TABLE . ' WHERE dead_at IS NOT NULL',
		);
	}

	/**
	 * Sanitized outcome stored on the row: the exception class and a
	 * truncated message. Handler errors describe the failure, never job
	 * payloads or credentials, and stay inside the VARCHAR(200) column.
	 * Truncation alone is not sanitization — an exception message can carry
	 * a URL with credentials or a query token — so URLs keep only scheme,
	 * host and path, and key-shaped secrets are replaced before the label
	 * is stored where member- and admin-facing diagnostics can read it.
	 */
	private static function errorLabel(Throwable $error): string
	{
		$message = preg_replace_callback(
			'~[a-z][a-z0-9+.-]*://[^\s<>"\']+~i',
			static function (array $match): string {
				$parts = parse_url($match[0]);
				if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
					return '[redacted]';
				}
				$path = $parts['path'] ?? '';

				return strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']) . $path;
			},
			$error->getMessage(),
		) ?? $error->getMessage();
		$message = preg_replace(
			'/(authorization|cookie|set-cookie|x-api-key)\s*[:=]\s*[^\r\n,;]+/i',
			'$1: [redacted]',
			$message,
		) ?? $message;
		$message = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $message) ?? $message;
		$message = preg_replace(
			'/(["\']?(?:password|passwd|secret|client_secret|access_token|refresh_token|api_key|apikey|private_key|token)["\']?\s*[:=]\s*)["\']?[^"\'\s,;&}]+/i',
			'$1[redacted]',
			$message,
		) ?? $message;
		$message = preg_replace('/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/', '[redacted]', $message) ?? $message;

		return substr(get_class($error) . ': ' . $message, 0, 200);
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @throws JsonException when a stored payload is not valid JSON
	 */
	private function hydrate(array $row, ?DateTimeImmutable $reservedAt = null): Job
	{
		$payload = json_decode((string) $row['payload'], true, 64, JSON_THROW_ON_ERROR);
		if (!is_array($payload)) {
			throw new UnexpectedValueException('A stored job payload must be a JSON object.');
		}

		$subject = null;
		if (isset($row['subject_type'], $row['subject_id']) && $row['subject_type'] !== null) {
			$ref = isset($row['subject_ref']) && is_string($row['subject_ref']) && $row['subject_ref'] !== ''
				? $row['subject_ref']
				: null;
			$subject = new JobSubject((string) $row['subject_type'], (string) $row['subject_id'], $ref);
		}

		if ($reservedAt === null && isset($row['reserved_at'])) {
			$reservedAt = Time::parse((string) $row['reserved_at']);
		}

		return new Job(
			id: (string) $row['id'],
			type: (string) $row['type'],
			payload: $payload,
			availableAt: Time::parse((string) $row['available_at']),
			attempts: (int) $row['attempts'],
			subject: $subject,
			reservedAt: $reservedAt,
		);
	}
}
