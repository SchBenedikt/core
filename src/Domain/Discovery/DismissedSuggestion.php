<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;

/**
 * One reader's permanent "stop suggesting this account" record.
 *
 * The pair (reader, target) is the identity, so dismissing twice updates
 * the stored row. The target is an opaque account id — a local user id
 * today, a remote actor id if a host source ever offers one — never
 * resolved or fetched by the core.
 */
final readonly class DismissedSuggestion
{
	public const MAX_USER_LENGTH = 255;

	public const MAX_TARGET_LENGTH = 512;

	public function __construct(
		public string $userId,
		public string $targetId,
		public DateTimeImmutable $createdAt,
	) {
		if ($userId === '' || mb_strlen($userId) > self::MAX_USER_LENGTH) {
			throw new InvalidArgumentException('A dismissed suggestion needs a bounded user id.');
		}

		if ($targetId === '' || mb_strlen($targetId) > self::MAX_TARGET_LENGTH) {
			throw new InvalidArgumentException('A dismissed suggestion needs a bounded target id.');
		}
	}

	/**
	 * @return array{target_id: string, created_at: string}
	 */
	public function toArray(): array
	{
		return [
			'target_id' => $this->targetId,
			'created_at' => Time::format($this->createdAt),
		];
	}
}
