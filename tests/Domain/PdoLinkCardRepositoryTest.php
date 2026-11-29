<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCardSchema;
use AlohaSocial\Core\Domain\LinkCard\PdoLinkCardRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoLinkCardRepositoryTest extends LinkCardRepositoryTestCase
{
	protected function repository(): LinkCardRepository
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		LinkCardSchema::create($database);

		return new PdoLinkCardRepository($database);
	}
}
