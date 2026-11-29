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
use Throwable;

/**
 * The backfill checkpoint store in SQL.
 *
 * `actor_id` is the primary key, so a repeated `save` is an update and two
 * schedulers cannot fork one actor's cursor. The update-then-insert order
 * mirrors the other PDO stores: a concurrent first save loses the insert
 * race and retries as an update.
 */
final class PdoRemoteBackfillCheckpointStore implements RemoteBackfillCheckpointStore
{
	private const COLUMNS = 'actor_id, outbox_url, state, page_url, embedded, item_offset,'
		. ' max_items, max_pages, pages, items, stored, duplicates, skipped,'
		. ' last_error, created_at, updated_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function find(string $actorId): ?RemoteBackfillCheckpoint
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemoteBackfillCheckpointSchema::TABLE
			. ' WHERE actor_id = :actor_id',
			['actor_id' => $actorId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function save(RemoteBackfillCheckpoint $checkpoint): void
	{
		$parameters = $this->parameters($checkpoint);

		if ($this->find($checkpoint->actorId) !== null) {
			$this->update($parameters);

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . RemoteBackfillCheckpointSchema::TABLE
				. ' (' . self::COLUMNS . ') VALUES ('
				. ' :actor_id, :outbox_url, :state, :page_url, :embedded, :item_offset,'
				. ' :max_items, :max_pages, :pages, :items, :stored, :duplicates,'
				. ' :skipped, :last_error, :created_at, :updated_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			// A concurrent schedule may have inserted the row between the
			// lookup and this insert; refresh it as an update instead of
			// reporting a duplicate actor.
			if ($this->find($checkpoint->actorId) === null) {
				if ($exception instanceof DatabaseException) {
					throw $exception;
				}

				throw new DatabaseException('The backfill checkpoint could not be stored.', 0, $exception);
			}

			$this->update($parameters);
		}
	}

	/**
	 * The update never touches `created_at`, so its parameter set drops the
	 * insert-only binding — PDO refuses a value for a missing placeholder.
	 *
	 * @param array<string, mixed> $parameters
	 */
	private function update(array $parameters): void
	{
		unset($parameters['created_at']);

		$this->db->execute(
			'UPDATE ' . RemoteBackfillCheckpointSchema::TABLE . ' SET'
			. ' outbox_url = :outbox_url, state = :state, page_url = :page_url,'
			. ' embedded = :embedded, item_offset = :item_offset,'
			. ' max_items = :max_items, max_pages = :max_pages,'
			. ' pages = :pages, items = :items, stored = :stored,'
			. ' duplicates = :duplicates, skipped = :skipped,'
			. ' last_error = :last_error, updated_at = :updated_at'
			. ' WHERE actor_id = :actor_id',
			$parameters,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parameters(RemoteBackfillCheckpoint $checkpoint): array
	{
		$cursor = $checkpoint->cursor;

		return [
			'actor_id' => $checkpoint->actorId,
			'outbox_url' => $checkpoint->outboxUrl,
			'state' => $checkpoint->state->value,
			'page_url' => $cursor?->pageUrl,
			'embedded' => $cursor !== null && $cursor->embedded ? 1 : 0,
			'item_offset' => $cursor?->itemOffset ?? 0,
			'max_items' => $checkpoint->maxItems,
			'max_pages' => $checkpoint->maxPages,
			'pages' => $checkpoint->pages,
			'items' => $checkpoint->items,
			'stored' => $checkpoint->stored,
			'duplicates' => $checkpoint->duplicates,
			'skipped' => $checkpoint->skipped,
			'last_error' => $checkpoint->lastError,
			'created_at' => Time::format($checkpoint->createdAt),
			'updated_at' => Time::format($checkpoint->updatedAt),
		];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): RemoteBackfillCheckpoint
	{
		$pageUrl = $row['page_url'] === null ? null : (string) $row['page_url'];
		$cursor = $pageUrl === null
			? null
			: new RemoteBackfillCursor(
				$pageUrl,
				(int) $row['embedded'] === 1,
				(int) $row['item_offset'],
			);

		return new RemoteBackfillCheckpoint(
			(string) $row['actor_id'],
			(string) $row['outbox_url'],
			RemoteBackfillState::from((string) $row['state']),
			$cursor,
			(int) $row['max_items'],
			(int) $row['max_pages'],
			(int) $row['pages'],
			(int) $row['items'],
			(int) $row['stored'],
			(int) $row['duplicates'],
			(int) $row['skipped'],
			$row['last_error'] === null ? null : (string) $row['last_error'],
			Time::parse((string) $row['created_at']),
			Time::parse((string) $row['updated_at']),
		);
	}
}
