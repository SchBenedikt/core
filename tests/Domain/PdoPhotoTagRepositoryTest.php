<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Tagging\PhotoTagRepository;
use AlohaSocial\Core\Domain\Tagging\PhotoTagSchema;
use AlohaSocial\Core\Domain\Tagging\PdoPhotoTagRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoPhotoTagRepositoryTest extends PhotoTagRepositoryTestCase
{
	private PhotoTagRepository $repository;

	protected function setUp(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		PhotoTagSchema::create($connection);

		$this->repository = new PdoPhotoTagRepository($connection);
	}

	protected function repository(): PhotoTagRepository
	{
		return $this->repository;
	}
}
