<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Gif\Gif;
use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The GIF catalog contract shared by the in-memory and SQL adapters.
 *
 * The catalog is the host admin surface: `all()` returns every entry,
 * newest first, because the picker and moderation views both page over it.
 */
abstract class GifCatalogTestCase extends TestCase
{
	abstract protected function catalog(): GifCatalog;

	private function gif(
		string $slug,
		string $createdAt = '2026-11-11T10:00:00Z',
	): Gif {
		return new Gif($slug, 'Title ' . $slug, 'att-' . $slug, null, null, Time::parse($createdAt));
	}

	public function testPutAndFindRoundTripsMetadata(): void
	{
		$catalog = $this->catalog();
		$catalog->put(new Gif(
			'party-parrot',
			'Party parrot',
			'att-1',
			'Tenor',
			'CC-BY-4.0',
			Time::parse('2026-11-11T10:00:00Z'),
		));

		$found = $catalog->find('party-parrot');

		self::assertNotNull($found);
		self::assertSame('party-parrot', $found->slug);
		self::assertSame('Party parrot', $found->title);
		self::assertSame('att-1', $found->attachmentId);
		self::assertSame('Tenor', $found->attribution);
		self::assertSame('CC-BY-4.0', $found->license);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($found->createdAt));
	}

	public function testAllReturnsNewestFirst(): void
	{
		$catalog = $this->catalog();
		$catalog->put($this->gif('older', '2026-11-10T10:00:00Z'));
		$catalog->put($this->gif('newer', '2026-11-12T10:00:00Z'));
		$catalog->put($this->gif('middle', '2026-11-11T10:00:00Z'));

		$slugs = [];
		foreach ($catalog->all() as $gif) {
			$slugs[] = $gif->slug;
		}

		self::assertSame(['newer', 'middle', 'older'], $slugs);
	}

	public function testPutReplacesAnExistingSlug(): void
	{
		$catalog = $this->catalog();
		$catalog->put($this->gif('wave'));
		$catalog->put(new Gif(
			'wave',
			'New title',
			'att-2',
			'GIPHY',
			null,
			Time::parse('2026-11-12T10:00:00Z'),
		));

		$found = $catalog->find('wave');

		self::assertNotNull($found);
		self::assertSame('New title', $found->title);
		self::assertSame('att-2', $found->attachmentId);
		self::assertSame('GIPHY', $found->attribution);
		self::assertNull($found->license);
	}

	public function testRemoveDropsTheEntry(): void
	{
		$catalog = $this->catalog();
		$catalog->put($this->gif('wave'));
		$catalog->remove('wave');

		self::assertNull($catalog->find('wave'));
		self::assertSame([], $catalog->all());
	}

	public function testFindRejectsSlugsTheCatalogCannotHold(): void
	{
		$catalog = $this->catalog();

		self::assertNull($catalog->find('not a slug'));
		self::assertNull($catalog->find('Upper'));
		self::assertNull($catalog->find(''));
		self::assertNull($catalog->find('a'));
	}
}
