<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Interaction;

use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use DateTimeImmutable;

use function array_filter;
use function array_fill_keys;
use function array_slice;
use function array_values;
use function ksort;
use function max;
use function strcmp;
use function usort;

/**
 * Reactions in memory, for tests, the demo and tools.
 */
final class InMemoryReactionRepository implements ReactionRepository
{
	/**
	 * @var array<string, Reaction>
	 */
	private array $rows = [];

	public function insert(Reaction $reaction): void
	{
		$id = $reaction->id();
		if (isset($this->rows[$id])) {
			throw new DatabaseException('The reaction is already stored.');
		}

		$this->rows[$id] = $reaction;
	}

	public function remove(
		ReactionDirection $direction,
		string $subjectId,
		string $objectId,
		ReactionKind $kind,
		?string $emoji,
	): bool {
		$id = $this->idFor($direction, $subjectId, $objectId, $kind, $emoji);
		if (!isset($this->rows[$id])) {
			return false;
		}

		unset($this->rows[$id]);

		return true;
	}

	public function find(
		ReactionDirection $direction,
		string $subjectId,
		string $objectId,
		ReactionKind $kind,
		?string $emoji,
	): ?Reaction {
		return $this->rows[$this->idFor($direction, $subjectId, $objectId, $kind, $emoji)] ?? null;
	}

	public function findByActivityId(string $activityId): ?Reaction
	{
		foreach ($this->rows as $row) {
			if ($row->activityId === $activityId) {
				return $row;
			}
		}

		return null;
	}

	public function countsForPosts(array $localPostIds): array
	{
		$counts = array_fill_keys(array_values($localPostIds), ['likes' => 0, 'emojis' => []]);
		foreach ($this->rows as $row) {
			if ($row->direction !== ReactionDirection::In || $row->localPostId === null) {
				continue;
			}

			if (!isset($counts[$row->localPostId])) {
				continue;
			}

			if ($row->kind === ReactionKind::Like) {
				$counts[$row->localPostId]['likes']++;
				continue;
			}

			$key = $row->emojiKey();
			$counts[$row->localPostId]['emojis'][$key] = ($counts[$row->localPostId]['emojis'][$key] ?? 0) + 1;
		}

		return $counts;
	}

	public function forSubject(ReactionDirection $direction, string $subjectId, array $objectIds): array
	{
		$rows = array_fill_keys(array_values($objectIds), []);
		foreach ($this->rows as $row) {
			if ($row->direction !== $direction || $row->subjectId !== $subjectId) {
				continue;
			}

			if (!isset($rows[$row->objectId])) {
				continue;
			}

			$rows[$row->objectId][] = $row;
		}

		return $rows;
	}

	public function countsForObjects(ReactionDirection $direction, array $objectIds, ReactionKind $kind): array
	{
		$counts = array_fill_keys(array_values(array_unique($objectIds)), 0);
		foreach ($this->rows as $row) {
			if ($row->direction !== $direction || $row->kind !== $kind) {
				continue;
			}

			if (array_key_exists($row->objectId, $counts)) {
				$counts[$row->objectId]++;
			}
		}

		return $counts;
	}

	public function emojiCountsForObjects(ReactionDirection $direction, array $objectIds): array
	{
		$counts = array_fill_keys(array_values(array_unique($objectIds)), []);
		foreach ($this->rows as $row) {
			if ($row->direction !== $direction || $row->kind !== ReactionKind::Emoji) {
				continue;
			}

			if (!array_key_exists($row->objectId, $counts)) {
				continue;
			}

			$key = $row->emojiKey();
			$counts[$row->objectId][$key] = ($counts[$row->objectId][$key] ?? 0) + 1;
		}

		foreach ($counts as &$emojis) {
			ksort($emojis);
		}
		unset($emojis);

		return $counts;
	}

	public function likesForPost(string $localPostId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		$rows = array_values(array_filter(
			$this->rows,
			static fn (Reaction $row): bool => $row->direction === ReactionDirection::In
				&& $row->localPostId === $localPostId
				&& $row->kind === ReactionKind::Like
				&& self::afterCursor($row, $before),
		));

		return self::page($rows, $limit);
	}

	public function forObject(
		ReactionDirection $direction,
		string $objectId,
		ReactionKind $kind,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
	): array {
		$rows = array_values(array_filter(
			$this->rows,
			static fn (Reaction $row): bool => $row->direction === $direction
				&& $row->objectId === $objectId
				&& $row->kind === $kind
				&& self::afterCursor($row, $before),
		));

		return self::page($rows, $limit);
	}

	/**
	 * Pages ordered by (created_at DESC, subject_id DESC), matching the SQL
	 * adapter's keyset filter on the reacting actor id.
	 *
	 * @param list<Reaction> $rows
	 *
	 * @return list<Reaction>
	 */
	private static function page(array $rows, int $limit): array
	{
		usort(
			$rows,
			static fn (Reaction $a, Reaction $b): int => $b->createdAt <=> $a->createdAt
				?: strcmp($b->subjectId, $a->subjectId),
		);

		return array_slice($rows, 0, max(1, $limit));
	}

	private static function afterCursor(Reaction $row, DateTimeImmutable|TimelineCursor|null $before): bool
	{
		if ($before === null) {
			return true;
		}

		if ($before instanceof TimelineCursor) {
			return $row->createdAt < $before->publishedAt
				|| ($row->createdAt == $before->publishedAt && strcmp($row->subjectId, $before->id) < 0);
		}

		return $row->createdAt < $before;
	}

	private function idFor(
		ReactionDirection $direction,
		string $subjectId,
		string $objectId,
		ReactionKind $kind,
		?string $emoji,
	): string {
		return Reaction::idFor($direction, $subjectId, $objectId, $kind, $emoji);
	}
}
