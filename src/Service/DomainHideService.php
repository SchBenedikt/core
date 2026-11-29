<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function is_string;
use function trim;

/**
 * Personal domain hides.
 *
 * A hide suppresses content authored on the domain from the owner's home
 * timeline. It is deliberately weaker than an instance domain block: it is
 * private, never federated and never changes what other readers see. Domain
 * matching reuses the moderation normalizer, so a bare host, an URL with a
 * scheme or a trailing dot all land on the same stored value; subdomains are
 * not implied, matching the instance policy.
 */
final class DomainHideService
{
	public const DEFAULT_LIMIT = 50;

	public const MAX_LIMIT = 200;

	public function __construct(
		private readonly HiddenDomainRepository $hides,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Hides a domain for the account; hiding it again is a successful no-op.
	 *
	 * @return array{0: HiddenDomain, 1: bool} the stored row and whether it was new
	 *
	 * @throws ValidationException when the input is not a usable domain
	 */
	public function hide(string $userId, mixed $domain): array
	{
		$normalized = is_string($domain) ? StoredModerationPolicy::normalizeDomain($domain) : null;
		if ($normalized === null) {
			throw new ValidationException(
				['domain' => 'The domain is not valid.'],
				'The domain is not valid.',
			);
		}

		$existing = $this->hides->find($userId, $normalized);
		if ($existing !== null) {
			return [$existing, false];
		}

		$hidden = new HiddenDomain($userId, $normalized, Time::toSecondPrecision($this->clock->now()));
		$this->hides->save($hidden);

		return [$hidden, true];
	}

	/**
	 * Removes the owner's hide. An absent or malformed domain is a no-op:
	 * unhide is idempotent and must not leak which domains are hidden.
	 */
	public function unhide(string $userId, mixed $domain): bool
	{
		$normalized = is_string($domain) ? StoredModerationPolicy::normalizeDomain($domain) : null;
		if ($normalized === null) {
			return false;
		}

		return $this->hides->remove($userId, $normalized);
	}

	/**
	 * Newest hides first.
	 *
	 * @return list<HiddenDomain>
	 *
	 * @throws InvalidCursorException
	 * @throws ValidationException when the cursor tag is not a domain
	 */
	public function page(
		string $userId,
		int $limit = self::DEFAULT_LIMIT,
		?string $before = null,
		?string $beforeDomain = null,
	): array {
		$beforeDomain = $beforeDomain === null || trim($beforeDomain) === ''
			? null
			: $this->domain($beforeDomain);

		return $this->hides->forUser(
			$userId,
			max(1, min(self::MAX_LIMIT, $limit)),
			$this->cursor($before),
			$beforeDomain,
		);
	}

	/**
	 * @throws InvalidCursorException
	 */
	private function cursor(?string $before): ?DateTimeImmutable
	{
		if ($before === null || trim($before) === '') {
			return null;
		}

		try {
			return Time::parse(trim($before));
		} catch (\Throwable) {
			throw new InvalidCursorException($before);
		}
	}

	/**
	 * @throws ValidationException
	 */
	private function domain(string $domain): string
	{
		$normalized = StoredModerationPolicy::normalizeDomain($domain);
		if ($normalized === null) {
			throw new ValidationException(
				['before_domain' => 'The cursor domain is not valid.'],
				'The cursor domain is not valid.',
			);
		}

		return $normalized;
	}
}
