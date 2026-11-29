<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Account;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;

/**
 * One private note one local account keeps about another account.
 *
 * Notes are owner-scoped metadata: only the owning account ever reads them,
 * they are never federated and they never appear in public projections.
 * The target id is the account id as the owner addressed it — a local user
 * id or a remote actor URL — so a note survives the target being remote.
 * A blank comment clears the note rather than storing one, so a stored
 * comment is always non-empty.
 */
final readonly class AccountNote
{
	public const MAX_OWNER_LENGTH = 255;

	public const MAX_TARGET_LENGTH = 512;

	/**
	 * The reference API counts the limit in characters, not bytes.
	 */
	public const MAX_COMMENT_LENGTH = 2000;

	public function __construct(
		public string $userId,
		public string $targetId,
		public string $comment,
		public DateTimeImmutable $createdAt,
		public DateTimeImmutable $updatedAt,
	) {
		if ($userId === '' || mb_strlen($userId) > self::MAX_OWNER_LENGTH) {
			throw new InvalidArgumentException('An account note needs an owner id of at most 255 characters.');
		}

		if ($targetId === '' || mb_strlen($targetId) > self::MAX_TARGET_LENGTH) {
			throw new InvalidArgumentException('An account note needs a target id of at most 512 characters.');
		}

		if ($comment === '' || mb_strlen($comment) > self::MAX_COMMENT_LENGTH) {
			throw new InvalidArgumentException('An account note needs a comment of 1 to 2000 characters.');
		}
	}

	/**
	 * @return array{comment: string, created_at: string, updated_at: string}
	 */
	public function toArray(): array
	{
		return [
			'comment' => $this->comment,
			'created_at' => Time::format($this->createdAt),
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
