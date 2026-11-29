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
 * One public endorsement: a local account featuring another account on its
 * profile.
 *
 * Endorsements are the account-level counterpart of post pins — they are
 * public profile metadata every reader sees, so they are stored with a
 * stable id and listed newest first. The target id is the account id as the
 * viewer addressed it: a local user id or a remote actor URL.
 * Featuring is idempotent by `(owner, target)`.
 */
final readonly class AccountEndorsement
{
	public const MAX_ID_LENGTH = 64;

	public const MAX_OWNER_LENGTH = 255;

	public const MAX_TARGET_LENGTH = 512;

	public function __construct(
		public string $id,
		public string $userId,
		public string $targetId,
		public DateTimeImmutable $endorsedAt,
	) {
		if ($id === '' || mb_strlen($id) > self::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('An account endorsement needs an id of at most 64 characters.');
		}

		if ($userId === '' || mb_strlen($userId) > self::MAX_OWNER_LENGTH) {
			throw new InvalidArgumentException('An account endorsement needs an owner id of at most 255 characters.');
		}

		if ($targetId === '' || mb_strlen($targetId) > self::MAX_TARGET_LENGTH) {
			throw new InvalidArgumentException('An account endorsement needs a target id of at most 512 characters.');
		}
	}

	/**
	 * @return array{id: string, endorsed_at: string}
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'endorsed_at' => Time::format($this->endorsedAt),
		];
	}
}
