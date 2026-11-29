<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Media\MediaRenditionRepository;
use AlohaSocial\Core\Domain\Media\MediaRenditionSchema;
use AlohaSocial\Core\Domain\Media\PdoMediaRenditionRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoMediaRenditionRepositoryTest extends MediaRenditionRepositoryTestCase
{
	protected function repository(): MediaRenditionRepository
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		MediaRenditionSchema::create($database);

		return new PdoMediaRenditionRepository($database);
	}
}
