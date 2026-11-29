<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionSchema;
use AlohaSocial\Core\Domain\Discovery\PdoDismissedSuggestionRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoDismissedSuggestionRepositoryTest extends DismissedSuggestionRepositoryTestCase
{
	private DismissedSuggestionRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		DismissedSuggestionSchema::create($connection);

		$this->repository = new PdoDismissedSuggestionRepository($connection);
	}

	protected function repository(): DismissedSuggestionRepository
	{
		return $this->repository;
	}
}
