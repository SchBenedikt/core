<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Domain\Gif\InMemoryGifCatalog;

final class InMemoryGifCatalogTest extends GifCatalogTestCase
{
	private InMemoryGifCatalog $catalog;

	protected function setUp(): void
	{
		$this->catalog = new InMemoryGifCatalog();
	}

	protected function catalog(): GifCatalog
	{
		return $this->catalog;
	}
}
