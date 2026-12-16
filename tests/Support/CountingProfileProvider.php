<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;

/** Profile provider that counts singular profile reads. */
final class CountingProfileProvider implements LocalActorProfileProvider
{
	public int $calls = 0;

	public function __construct(private readonly InMemoryLocalActorProfileProvider $inner)
	{
	}

	public function resetCounts(): void
	{
		$this->calls = 0;
	}

	public function profile(string $userId): ?LocalActorProfile
	{
		++$this->calls;

		return $this->inner->profile($userId);
	}
}
