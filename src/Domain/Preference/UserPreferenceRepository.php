<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Preference;

/**
 * Owner-scoped account preferences.
 */
interface UserPreferenceRepository
{
	public function preference(string $userId): ?UserPreference;

	public function savePreference(UserPreference $preference): void;

	public function deletePreference(string $userId): void;
}
