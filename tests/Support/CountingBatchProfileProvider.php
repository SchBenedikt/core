<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Federation\BatchLocalActorProfiles;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;

/** Batch-capable profile provider that counts singular vs batch profile reads. */
final class CountingBatchProfileProvider implements LocalActorProfileProvider, BatchLocalActorProfiles
{
	public int $profileCalls = 0;

	public int $batchCalls = 0;

	public function __construct(private readonly InMemoryLocalActorProfileProvider $inner)
	{
	}

	public function resetCounts(): void
	{
		$this->profileCalls = 0;
		$this->batchCalls = 0;
	}

	public function profile(string $userId): ?LocalActorProfile
	{
		++$this->profileCalls;

		return $this->inner->profile($userId);
	}

	public function profilesForUsers(array $userIds): array
	{
		++$this->batchCalls;

		return $this->inner->profilesForUsers($userIds);
	}
}
