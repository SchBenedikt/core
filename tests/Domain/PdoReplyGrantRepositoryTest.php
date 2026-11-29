<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Post\PdoReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\ReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\ReplyGrantSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoReplyGrantRepositoryTest extends ReplyGrantRepositoryTestCase
{
	protected function repository(): ReplyGrantRepository
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		ReplyGrantSchema::create($connection);

		return new PdoReplyGrantRepository($connection);
	}
}
