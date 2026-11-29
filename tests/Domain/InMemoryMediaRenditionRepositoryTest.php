<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Media\InMemoryMediaRenditionRepository;
use AlohaSocial\Core\Domain\Media\MediaRenditionRepository;

final class InMemoryMediaRenditionRepositoryTest extends MediaRenditionRepositoryTestCase
{
	protected function repository(): MediaRenditionRepository
	{
		return new InMemoryMediaRenditionRepository();
	}
}
