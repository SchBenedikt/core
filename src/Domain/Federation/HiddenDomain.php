<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;

/**
 * One local account's personal hide of a whole remote domain.
 *
 * A domain hide is private to its owner and suppresses content authored on
 * that domain from the owner's home timeline. It is not an instance policy:
 * federation, search visibility for others and moderation are unaffected.
 * The pair (user, domain) is the identity, so a repeat updates the row.
 */
final readonly class HiddenDomain
{
	public const MAX_USER_LENGTH = 255;

	public const MAX_DOMAIN_LENGTH = 253;

	public function __construct(
		public string $userId,
		public string $domain,
		public DateTimeImmutable $createdAt,
	) {
		if ($userId === '' || mb_strlen($userId) > self::MAX_USER_LENGTH) {
			throw new InvalidArgumentException('A domain hide needs a user id of at most 255 characters.');
		}

		if ($domain === '' || mb_strlen($domain) > self::MAX_DOMAIN_LENGTH) {
			throw new InvalidArgumentException('A domain hide needs a domain of at most 253 characters.');
		}
	}

	/**
	 * @return array{domain: string, created_at: string}
	 */
	public function toArray(): array
	{
		return [
			'domain' => $this->domain,
			'created_at' => Time::format($this->createdAt),
		];
	}
}
