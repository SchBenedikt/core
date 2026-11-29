<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

final class InMemoryFeedPreferenceRepository implements FeedPreferenceRepository
{
	/** @var array<string, FeedPreference> */
	private array $preferences = [];

	public function preference(string $userId): ?FeedPreference
	{
		return $this->preferences[$userId] ?? null;
	}

	public function savePreference(FeedPreference $preference): void
	{
		$this->preferences[$preference->userId] = $preference;
	}

	public function deletePreference(string $userId): void
	{
		unset($this->preferences[$userId]);
	}
}
