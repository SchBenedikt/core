<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\PdoRemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoRemoteEmojiRepositoryTest extends RemoteEmojiRepositoryTestCase
{
	protected function repository(): RemoteEmojiRepository
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		RemoteEmojiSchema::create($database);

		return new PdoRemoteEmojiRepository($database);
	}
}
