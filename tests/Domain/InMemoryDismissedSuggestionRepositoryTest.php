<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Discovery\InMemoryDismissedSuggestionRepository;

final class InMemoryDismissedSuggestionRepositoryTest extends DismissedSuggestionRepositoryTestCase
{
	private DismissedSuggestionRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryDismissedSuggestionRepository();
	}

	protected function repository(): DismissedSuggestionRepository
	{
		return $this->repository;
	}
}
