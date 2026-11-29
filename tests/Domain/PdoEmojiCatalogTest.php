<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Domain\Emoji\EmojiSchema;
use AlohaSocial\Core\Domain\Emoji\PdoEmojiCatalog;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoEmojiCatalogTest extends EmojiCatalogTestCase
{
	protected function catalog(): EmojiCatalog
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		EmojiSchema::create($database);

		return new PdoEmojiCatalog($database);
	}
}
