<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Interaction;

use DateTimeImmutable;
use AlohaSocial\Core\Domain\Post\TimelineCursor;

/**
 * Storage of federated reactions in both directions.
 *
 * The repository is deliberately not a "counts cache": counts are derived
 * from the rows, so an Undo always removes the same row a count added. A
 * duplicate identity is a storage error; the caller treats it as "already
 * applied" after re-reading, which is what makes a retransmitted Like
 * idempotent.
 */
interface ReactionRepository
{
	/**
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the identity already exists
	 */
	public function insert(Reaction $reaction): void;

	/**
	 * Deletes one identity. Removing an absent reaction is a no-op.
	 *
	 * @return bool whether a row was removed
	 */
	public function remove(
		ReactionDirection $direction,
		string $subjectId,
		string $objectId,
		ReactionKind $kind,
		?string $emoji,
	): bool;

	public function find(
		ReactionDirection $direction,
		string $subjectId,
		string $objectId,
		ReactionKind $kind,
		?string $emoji,
	): ?Reaction;

	/**
	 * Resolves an `Undo` that embeds only the reaction activity id. Includes
	 * removed rows only if the adapter never deletes; implementations may
	 * return null after an Undo, and callers treat that as already undone.
	 */
	public function findByActivityId(string $activityId): ?Reaction;

	/**
	 * Inbound counts for local posts, keyed by local post id.
	 *
	 * @param list<string> $localPostIds
	 *
	 * @return array<string, array{likes: int, emojis: array<string, int>}> every requested id
	 */
	public function countsForPosts(array $localPostIds): array;

	/**
	 * Outbound reactions of one subject for several remote objects.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, list<Reaction>> every requested object id
	 */
	public function forSubject(ReactionDirection $direction, string $subjectId, array $objectIds): array;

	/**
	 * Stored reactions of one direction and kind per remote object id.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, int> every requested object id, zero when unknown
	 */
	public function countsForObjects(ReactionDirection $direction, array $objectIds, ReactionKind $kind): array;

	/**
	 * Stored emoji reactions of one direction per remote object id, aggregated
	 * across every subject.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, array<string, int>> every requested object id to
	 *         emoji key to count; an object without emoji reactions maps to []
	 */
	public function emojiCountsForObjects(ReactionDirection $direction, array $objectIds): array;

	/**
	 * Inbound Like rows of one local post, newest first.
	 *
	 * The member identity is the reacting actor id; ordering by creation
	 * time then subject id lets a {@see TimelineCursor} continue a
	 * collection page without repeating or skipping an account.
	 *
	 * @return list<Reaction>
	 */
	public function likesForPost(string $localPostId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array;

	/**
	 * Stored reactions of one direction, object and kind, newest first.
	 *
	 * The member identity is the subject id; this is the observed
	 * engagement membership of a remote object, not a peer-reported list.
	 *
	 * @return list<Reaction>
	 */
	public function forObject(
		ReactionDirection $direction,
		string $objectId,
		ReactionKind $kind,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
	): array;
}
