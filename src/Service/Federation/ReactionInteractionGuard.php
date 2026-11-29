<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;

use function is_string;

/**
 * Applies the outbound-reaction identity rule at dispatch time.
 *
 * A `Like`, `Announce` or `EmojiReact` job is current only while the exact
 * lifecycle it announces is still stored: the reaction row must exist and
 * carry the same activity id, so a like→undo→like sequence cannot let the
 * first Like's retry resurrect a reaction the account already replaced.
 *
 * An `Undo` job is current only while no reaction of the same identity
 * exists: the row is removed before the job is queued, so any row found at
 * dispatch belongs to a newer lifecycle and the stale Undo must not reach
 * the peer — sending it would erase the newer reaction.
 */
final class ReactionInteractionGuard implements OutboundInteractionGuard
{
	public function __construct(
		private readonly ReactionRepository $reactions,
	) {
	}

	public function isCurrent(array $descriptor): bool
	{
		$subjectId = $descriptor['subject_id'] ?? null;
		$objectId = $descriptor['object_id'] ?? null;
		$activityId = $descriptor['activity_id'] ?? null;
		$operation = $descriptor['operation'] ?? null;
		$kind = $descriptor['kind'] ?? null;
		$emoji = $descriptor['emoji'] ?? null;

		if (
			!is_string($subjectId) || $subjectId === ''
			|| !is_string($objectId) || $objectId === ''
			|| !is_string($activityId) || $activityId === ''
			|| !is_string($operation) || ($operation !== 'add' && $operation !== 'undo')
		) {
			throw new InvalidJobPayloadException(
				'A reaction delivery guard needs subject_id, object_id, activity_id, kind and operation.',
			);
		}

		$reactionKind = is_string($kind) ? ReactionKind::tryFrom($kind) : null;
		if ($reactionKind === null) {
			throw new InvalidJobPayloadException('A reaction delivery guard has an unknown kind.');
		}

		if ($reactionKind === ReactionKind::Emoji) {
			if (!is_string($emoji) || $emoji === '') {
				throw new InvalidJobPayloadException('An emoji reaction delivery guard needs an emoji.');
			}
		} elseif ($emoji !== null) {
			throw new InvalidJobPayloadException('A like or boost delivery guard cannot carry an emoji.');
		}

		$stored = $this->reactions->find(
			ReactionDirection::Out,
			$subjectId,
			$objectId,
			$reactionKind,
			$emoji,
		);

		return $operation === 'add'
			? $stored !== null && $stored->activityId === $activityId
			: $stored === null;
	}
}
