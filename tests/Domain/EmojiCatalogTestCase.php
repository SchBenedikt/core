<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The emoji catalog contract shared by the in-memory and SQL adapters.
 *
 * The catalog is the host admin surface: `all()` returns every emoji,
 * including picker-hidden ones, because rendering follows the shortcode
 * wherever it is written.
 */
abstract class EmojiCatalogTestCase extends TestCase
{
	abstract protected function catalog(): EmojiCatalog;

	public function testPutAndFindRoundTripsMetadata(): void
	{
		$catalog = $this->catalog();
		$catalog->put(new CustomEmoji('party_parrot', 'smileys', true, 'att-1'));

		$found = $catalog->find('party_parrot');

		self::assertNotNull($found);
		self::assertSame('party_parrot', $found->shortcode);
		self::assertSame('smileys', $found->category);
		self::assertTrue($found->visibleInPicker);
		self::assertSame('att-1', $found->attachmentId);
	}

	public function testAllIncludesPickerHiddenEmoji(): void
	{
		$catalog = $this->catalog();
		$catalog->put(new CustomEmoji('visible', null, true, 'att-1'));
		$catalog->put(new CustomEmoji('hidden', null, false, 'att-2'));

		$shortcodes = [];
		foreach ($catalog->all() as $emoji) {
			$shortcodes[] = $emoji->shortcode;
		}

		self::assertContains('visible', $shortcodes);
		self::assertContains('hidden', $shortcodes);
	}

	public function testPutReplacesAnExistingShortcode(): void
	{
		$catalog = $this->catalog();
		$catalog->put(new CustomEmoji('wave', null, true, 'att-1'));
		$catalog->put(new CustomEmoji('wave', 'gestures', false, 'att-2'));

		$found = $catalog->find('wave');

		self::assertNotNull($found);
		self::assertSame('gestures', $found->category);
		self::assertFalse($found->visibleInPicker);
		self::assertSame('att-2', $found->attachmentId);
	}

	public function testRemoveDropsTheEntry(): void
	{
		$catalog = $this->catalog();
		$catalog->put(new CustomEmoji('wave', null, true, 'att-1'));
		$catalog->remove('wave');

		self::assertNull($catalog->find('wave'));
		self::assertSame([], $catalog->all());
	}

	public function testFindRejectsShortcodesTheCatalogCannotHold(): void
	{
		$catalog = $this->catalog();

		self::assertNull($catalog->find('not a shortcode'));
		self::assertNull($catalog->find(':wave:'));
		self::assertNull($catalog->find('wave@remote.example'));
		self::assertNull($catalog->find(''));
	}
}
