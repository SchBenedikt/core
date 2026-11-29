<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\LinkCard\InMemoryLinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;

final class InMemoryLinkCardRepositoryTest extends LinkCardRepositoryTestCase
{
	protected function repository(): LinkCardRepository
	{
		return new InMemoryLinkCardRepository();
	}
}
