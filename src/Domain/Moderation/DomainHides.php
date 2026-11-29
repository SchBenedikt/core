<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Moderation;

use function in_array;

/**
 * Whether an actor's domain is inside a reader's personal hide set.
 *
 * Every surface that honours personal domain hides — timelines, search,
 * notifications, stream recipients — matches through this one rule so the
 * semantics cannot drift: the actor id is reduced to its normalized host
 * and compared against the stored, already-normalized domains. A local
 * account id carries no host and can never match.
 */
final class DomainHides
{
	/**
	 * @param list<string> $hiddenDomains normalized domains from
	 *        `HiddenDomainRepository::domainsFor`
	 */
	public static function actorIsHidden(array $hiddenDomains, string $actorId): bool
	{
		if ($hiddenDomains === []) {
			return false;
		}

		$domain = StoredModerationPolicy::domainOf($actorId);

		return $domain !== null && in_array($domain, $hiddenDomains, true);
	}
}
