<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Domain\Gif\GifSchema;
use AlohaSocial\Core\Domain\Gif\PdoGifCatalog;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoGifCatalogTest extends GifCatalogTestCase
{
	protected function catalog(): GifCatalog
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		GifSchema::create($database);

		return new PdoGifCatalog($database);
	}
}
