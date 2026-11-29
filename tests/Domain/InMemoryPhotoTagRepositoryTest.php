<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Tagging\InMemoryPhotoTagRepository;
use AlohaSocial\Core\Domain\Tagging\PhotoTagRepository;

final class InMemoryPhotoTagRepositoryTest extends PhotoTagRepositoryTestCase
{
	private PhotoTagRepository $repository;

	protected function setUp(): void
	{
		$this->repository = new InMemoryPhotoTagRepository();
	}

	protected function repository(): PhotoTagRepository
	{
		return $this->repository;
	}
}
