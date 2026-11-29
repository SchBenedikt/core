<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFeedSubscriptionRepository;

final class InMemoryAtprotoFeedSubscriptionRepositoryTest extends AtprotoFeedSubscriptionRepositoryTestCase
{
	private InMemoryAtprotoFeedSubscriptionRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryAtprotoFeedSubscriptionRepository();
	}

	protected function repository(): InMemoryAtprotoFeedSubscriptionRepository
	{
		return $this->repository;
	}
}
