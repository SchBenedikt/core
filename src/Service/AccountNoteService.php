<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Account\AccountNote;
use AlohaSocial\Core\Domain\Account\AccountNoteRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\Time;

use function is_string;
use function mb_strlen;
use function trim;

/**
 * Private owner-scoped notes one account keeps about another.
 *
 * A note is never federated and never leaves its owner: the repository is
 * always queried with the authenticated account id, and the relationship
 * projections are the only readers. The comment limit is counted in
 * characters, matching the reference API; an empty comment clears the note
 * instead of storing a blank one.
 */
final class AccountNoteService
{
	public function __construct(
		private readonly AccountNoteRepository $notes,
		private readonly Clock $clock,
	) {
	}

	/**
	 * The owner's note about the target, or null when none is stored.
	 */
	public function note(string $userId, string $targetId): ?AccountNote
	{
		return $this->notes->find($userId, $targetId);
	}

	/**
	 * Stores or clears the owner's note about the target.
	 *
	 * @return bool whether a note is stored afterwards — false when the
	 *              comment was blank and any existing note was removed
	 *
	 * @throws ValidationException when the comment is not a string or is
	 *                             longer than {@see AccountNote::MAX_COMMENT_LENGTH}
	 */
	public function set(string $userId, string $targetId, mixed $comment): bool
	{
		if (!is_string($comment)) {
			throw new ValidationException(['comment' => 'The note must be a string.']);
		}

		$comment = trim($comment);
		if ($comment === '') {
			$this->notes->remove($userId, $targetId);

			return false;
		}

		if (mb_strlen($comment) > AccountNote::MAX_COMMENT_LENGTH) {
			throw new ValidationException([
				'comment' => 'The note must be at most ' . AccountNote::MAX_COMMENT_LENGTH . ' characters.',
			]);
		}

		$now = Time::toSecondPrecision($this->clock->now());
		$existing = $this->notes->find($userId, $targetId);

		$this->notes->save(new AccountNote(
			userId: $userId,
			targetId: $targetId,
			comment: $comment,
			createdAt: $existing?->createdAt ?? $now,
			updatedAt: $now,
		));

		return true;
	}
}
