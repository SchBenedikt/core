<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Discovery;

use function array_values;

/**
 * Per-reader dismissed suggestions in memory, for tests and the demo.
 */
final class InMemoryDismissedSuggestionRepository implements DismissedSuggestionRepository
{
	/**
	 * @var array<string, DismissedSuggestion>
	 */
	private array $dismissals = [];

	public function save(DismissedSuggestion $dismissal): void
	{
		$this->dismissals[$this->key($dismissal->userId, $dismissal->targetId)] = $dismissal;
	}

	public function dismissedAmong(string $userId, array $targetIds): array
	{
		$dismissed = [];
		foreach (array_values($targetIds) as $targetId) {
			if (isset($this->dismissals[$this->key($userId, $targetId)])) {
				$dismissed[] = $targetId;
			}
		}

		return $dismissed;
	}

	private function key(string $userId, string $targetId): string
	{
		return $userId . "\0" . $targetId;
	}
}
