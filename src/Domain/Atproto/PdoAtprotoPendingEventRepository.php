<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDOException;
use Throwable;

use function array_map;
use function max;

/**
 * SQL adapter for the pending destructive-hint queue.
 *
 * Enqueue is a find-then-write upsert keyed by `(source, kind, subject)` so
 * a repeated hint from a flaky relay cannot grow the queue unboundedly.
 */
final class PdoAtprotoPendingEventRepository implements AtprotoPendingEventRepository
{
	private const COLUMNS = 'source, kind, subject, did, collection, rkey, uri, cid,'
		. ' attempts, received_at, last_attempt_at';

	public function __construct(private readonly Connection $db)
	{
	}

	public function enqueue(AtprotoPendingEvent $event): void
	{
		$parameters = [
			'source' => $event->source,
			'kind' => $event->kind->value,
			'subject' => $event->subject(),
			'did' => $event->did,
			'collection' => $event->collection,
			'rkey' => $event->rkey,
			'uri' => $event->uri,
			'cid' => $event->cid,
			'attempts' => $event->attempts,
			'received_at' => Time::format($event->receivedAt),
			'last_attempt_at' => $event->lastAttemptAt === null ? null : Time::format($event->lastAttemptAt),
		];

		$existing = $this->find($event->source, $event->kind, $event->subject());
		if ($existing !== null) {
			// Keep the attempt history; refresh the claim's freshest fields.
			$parameters['attempts'] = $existing->attempts;
			$parameters['last_attempt_at'] = $existing->lastAttemptAt === null
				? null
				: Time::format($existing->lastAttemptAt);
			$parameters['cid'] = $event->cid ?? $existing->cid;

			try {
				$this->db->execute(
					'UPDATE ' . AtprotoPendingEventSchema::TABLE . ' SET'
					. ' did = :did, collection = :collection, rkey = :rkey, uri = :uri,'
					. ' cid = :cid, received_at = :received_at, last_attempt_at = :last_attempt_at'
					. ' WHERE source = :source AND kind = :kind AND subject = :subject',
					[
						'did' => $parameters['did'],
						'collection' => $parameters['collection'],
						'rkey' => $parameters['rkey'],
						'uri' => $parameters['uri'],
						'cid' => $parameters['cid'],
						'received_at' => $parameters['received_at'],
						'last_attempt_at' => $parameters['last_attempt_at'],
						'source' => $parameters['source'],
						'kind' => $parameters['kind'],
						'subject' => $parameters['subject'],
					],
				);
			} catch (PDOException $exception) {
				throw new DatabaseException('Pending event could not be saved.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . AtprotoPendingEventSchema::TABLE . ' (' . self::COLUMNS . ')'
				. ' VALUES (:source, :kind, :subject, :did, :collection, :rkey, :uri, :cid,'
				. ' :attempts, :received_at, :last_attempt_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('Pending event could not be stored.', 0, $exception);
		}
	}

	public function pending(int $limit): array
	{
		try {
			$rows = $this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . AtprotoPendingEventSchema::TABLE
				. ' ORDER BY received_at ASC, subject ASC LIMIT ' . max(1, $limit),
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Pending events could not be read.', 0, $exception);
		}

		return array_map($this->hydrate(...), $rows);
	}

	public function remove(string $source, AtprotoPendingKind $kind, string $subject): void
	{
		try {
			$this->db->execute(
				'DELETE FROM ' . AtprotoPendingEventSchema::TABLE
				. ' WHERE source = :source AND kind = :kind AND subject = :subject',
				['source' => $source, 'kind' => $kind->value, 'subject' => $subject],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Pending event could not be removed.', 0, $exception);
		}
	}

	public function recordAttempt(string $source, AtprotoPendingKind $kind, string $subject, DateTimeImmutable $at): void
	{
		try {
			$this->db->execute(
				'UPDATE ' . AtprotoPendingEventSchema::TABLE . ' SET attempts = attempts + 1,'
				. ' last_attempt_at = :at'
				. ' WHERE source = :source AND kind = :kind AND subject = :subject',
				['at' => Time::format($at), 'source' => $source, 'kind' => $kind->value, 'subject' => $subject],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Pending event attempt could not be recorded.', 0, $exception);
		}
	}

	private function find(string $source, AtprotoPendingKind $kind, string $subject): ?AtprotoPendingEvent
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . AtprotoPendingEventSchema::TABLE
				. ' WHERE source = :source AND kind = :kind AND subject = :subject',
				['source' => $source, 'kind' => $kind->value, 'subject' => $subject],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('Pending event could not be read.', 0, $exception);
		}

		return $row === null ? null : $this->hydrate($row);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): AtprotoPendingEvent
	{
		$kind = AtprotoPendingKind::from((string) $row['kind']);
		$lastAttemptAt = $row['last_attempt_at'] ?? null;

		return new AtprotoPendingEvent(
			source: (string) $row['source'],
			kind: $kind,
			did: (string) $row['did'],
			receivedAt: Time::parse((string) $row['received_at']),
			collection: self::nullableString($row['collection'] ?? null),
			rkey: self::nullableString($row['rkey'] ?? null),
			uri: self::nullableString($row['uri'] ?? null),
			cid: self::nullableString($row['cid'] ?? null),
			attempts: (int) ($row['attempts'] ?? 0),
			lastAttemptAt: is_string($lastAttemptAt) && $lastAttemptAt !== '' ? Time::parse($lastAttemptAt) : null,
		);
	}

	private static function nullableString(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}

		$value = (string) $value;

		return $value === '' ? null : $value;
	}
}
