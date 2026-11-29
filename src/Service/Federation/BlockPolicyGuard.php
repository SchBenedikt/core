<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;

use function is_string;

/**
 * Re-checks the block edges at dispatch time.
 *
 * The enqueue path already refuses interactions across a block in either
 * direction; this guard repeats that check when the worker actually sends,
 * so a block created while the job waited in the queue still wins. The
 * reasons are stable codes the delivery record keeps: `subject_blocked_actor`
 * for the local account's own block, `actor_blocked_subject` for the
 * remote actor's.
 *
 * Mute is deliberately not consulted: a mute suppresses notifications and
 * timelines, never federation delivery, matching the enqueue-time rule.
 */
final class BlockPolicyGuard implements OutboundPolicyGuard
{
	public function __construct(
		private readonly BlockRepository $blocks,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
	) {
	}

	public function dropReason(array $descriptor): ?string
	{
		$subjectId = $descriptor['subject_id'] ?? null;
		$actorId = $descriptor['actor_id'] ?? null;

		if (
			!is_string($subjectId) || $subjectId === ''
			|| !is_string($actorId) || $actorId === ''
		) {
			throw new InvalidJobPayloadException(
				'A delivery policy guard needs subject_id and actor_id.',
			);
		}

		if ($this->blocks->findByActor($subjectId, $actorId) !== null) {
			return 'subject_blocked_actor';
		}

		if ($this->inboundBlocks?->isBlocked($subjectId, $actorId) === true) {
			return 'actor_blocked_subject';
		}

		return null;
	}
}
