<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Moderation;

/**
 * The instance-wide answer used by ingest, delivery and local timelines.
 *
 * It is separate from the per-reader block list: a policy refusal applies to
 * every local account and is the moderator's decision, not a preference.
 *
 * The two actor answers differ on purpose: {@see allowsActor} decides whether
 * the actor's content may appear to local audiences (a silence or a
 * suspension hides it), while {@see allowsFederation} decides whether the
 * instance may exchange activities with the actor — only a suspension or a
 * domain block refuses that; a silenced actor is still ingested and delivered
 * to, its content is merely hidden locally.
 */
interface ModerationPolicy
{
	public function allowsActor(string $actorId): bool;

	public function allowsDomain(string $domain): bool;

	public function allowsFederation(string $actorId): bool;
}
