<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionSchema;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoAtprotoFeedSubscriptionRepositoryTest extends AtprotoFeedSubscriptionRepositoryTestCase
{
	private AtprotoFeedSubscriptionRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		AtprotoFeedSubscriptionSchema::create($connection);
		$this->repository = new PdoAtprotoFeedSubscriptionRepository($connection);
	}

	protected function repository(): AtprotoFeedSubscriptionRepository
	{
		return $this->repository;
	}
}
