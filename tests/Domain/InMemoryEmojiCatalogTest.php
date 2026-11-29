<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Domain\Emoji\InMemoryEmojiCatalog;

final class InMemoryEmojiCatalogTest extends EmojiCatalogTestCase
{
	private InMemoryEmojiCatalog $catalog;

	protected function setUp(): void
	{
		$this->catalog = new InMemoryEmojiCatalog();
	}

	protected function catalog(): EmojiCatalog
	{
		return $this->catalog;
	}
}
