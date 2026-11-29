<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;

final class InMemoryRemoteEmojiRepositoryTest extends RemoteEmojiRepositoryTestCase
{
	protected function repository(): RemoteEmojiRepository
	{
		return new InMemoryRemoteEmojiRepository();
	}
}
