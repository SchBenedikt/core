<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

use function array_slice;
use function count;

/**
 * A fixed discoverable-account list for tests, the demo and tools.
 *
 * Entries are kept in the order they were supplied: the host owns the
 * ranking, this adapter only stores it.
 */
final class InMemoryDiscoverableAccountSource implements DiscoverableAccountSource
{
	/**
	 * @var list<DiscoverableAccount>
	 */
	private array $accounts;

	/**
	 * @param list<DiscoverableAccount|string> $accounts ids or ready entries
	 */
	public function __construct(array $accounts = [])
	{
		$this->accounts = [];
		foreach ($accounts as $account) {
			$this->accounts[] = $account instanceof DiscoverableAccount
				? $account
				: new DiscoverableAccount($account);
		}
	}

	public function page(int $limit, int $offset): array
	{
		return array_slice($this->accounts, max(0, $offset), max(0, $limit));
	}

	public function count(): int
	{
		return count($this->accounts);
	}
}
