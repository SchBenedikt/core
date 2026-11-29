<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Post\InMemoryReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\ReplyGrantRepository;

final class InMemoryReplyGrantRepositoryTest extends ReplyGrantRepositoryTestCase
{
	protected function repository(): ReplyGrantRepository
	{
		return new InMemoryReplyGrantRepository();
	}
}
