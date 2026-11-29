<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Preference;

final class InMemoryUserPreferenceRepository implements UserPreferenceRepository
{
	/** @var array<string, UserPreference> */
	private array $preferences = [];

	public function preference(string $userId): ?UserPreference
	{
		return $this->preferences[$userId] ?? null;
	}

	public function savePreference(UserPreference $preference): void
	{
		$this->preferences[$preference->userId] = $preference;
	}

	public function deletePreference(string $userId): void
	{
		unset($this->preferences[$userId]);
	}
}
