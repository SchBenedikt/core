<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

interface FeedPreferenceRepository
{
	public function preference(string $userId): ?FeedPreference;

	public function savePreference(FeedPreference $preference): void;

	public function deletePreference(string $userId): void;
}
