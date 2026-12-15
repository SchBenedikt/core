<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Moderation;

/**
 * Durable actor/domain policy actions.
 *
 * Reads only ever return active rows; reversal is a stamp, not a delete, so
 * the decision history stays inspectable.
 */
interface ModerationActionRepository
{
	public function insert(ModerationAction $action): void;

	public function find(string $id): ?ModerationAction;

	public function findActive(ModerationActionKind $kind, string $target): ?ModerationAction;

	/**
	 * Newest active actions first.
	 *
	 * @return list<ModerationAction>
	 */
	public function active(?ModerationActionKind $kind = null, int $limit = 100): array;

	/**
	 * Newest actions for one target, including reversed ones.
	 *
	 * @return list<ModerationAction>
	 */
	public function historyFor(string $target, int $limit = 100): array;

	/**
	 * Every stored action (including reversed ones), oldest
	 * first — the audit trail a cutover must not drop. This is
	 * the cutover-export enumeration; active() stays the policy
	 * read.
	 *
	 * @return list<ModerationAction>
	 */
	public function allActions(): array;

	/**
	 * active -> reversed. False when it was already reversed or is missing.
	 */
	public function reverse(string $id, string $moderatorId, string $note, \DateTimeImmutable $at): bool;

	public function isDomainBlocked(string $domain): bool;

	/**
	 * True when the actor is silenced or suspended: its content is withheld
	 * from local audiences. A silence alone does not restrict federation.
	 */
	public function isActorRestricted(string $actorId): bool;

	/**
	 * True only for an active suspension. Suspension — unlike a silence —
	 * refuses the actor's activities at ingest and outbound delivery.
	 */
	public function isActorSuspended(string $actorId): bool;

	/**
	 * Batch form of {@see isActorRestricted()}: the subset of the given
	 * actor ids that is restricted, keyed by actor id. One query for a
	 * whole timeline page instead of one per entry.
	 *
	 * @param list<string> $actorIds
	 * @return array<string, true>
	 */
	public function restrictedActors(array $actorIds): array;

	/**
	 * Batch form of {@see isDomainBlocked()}: the subset of the given
	 * domains that is blocked, keyed by domain.
	 *
	 * @param list<string> $domains
	 * @return array<string, true>
	 */
	public function blockedDomains(array $domains): array;
}
