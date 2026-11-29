<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use AlohaSocial\Core\Platform\Db\DatabaseException;

use function array_values;

final class InMemoryReplyGrantRepository implements ReplyGrantRepository
{
	/**
	 * @var array<string, ReplyGrant>
	 */
	private array $grants = [];

	public function insert(ReplyGrant $grant): void
	{
		if (isset($this->grants[$grant->id])) {
			throw new DatabaseException('The reply grant id already exists.');
		}

		foreach ($this->grants as $existing) {
			if ($existing->replyObjectId === $grant->replyObjectId) {
				throw new DatabaseException('This reply already has a grant.');
			}
		}

		$this->grants[$grant->id] = $grant;
	}

	public function find(string $id): ?ReplyGrant
	{
		return $this->grants[$id] ?? null;
	}

	/**
	 * @return list<ReplyGrant>
	 */
	public function all(): array
	{
		return array_values($this->grants);
	}
}
