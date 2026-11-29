<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Gif\Gif;
use AlohaSocial\Core\Domain\Gif\InMemoryGifCatalog;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Service\GifNotFoundException;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function hex2bin;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

/**
 * The curated GIF catalog service: picker search, the admin add/remove
 * surface and the copy-on-attach rule that keeps a post's picture when an
 * administrator retires a catalog entry.
 */
final class GifServiceTest extends TestCase
{
	private string $directory;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryGifCatalog $catalog;

	private Application $app;

	protected function setUp(): void
	{
		$this->directory = sys_get_temp_dir() . '/alohasocial-gif-' . bin2hex(random_bytes(8));
		mkdir($this->directory, 0o770, true);
		$this->attachments = new InMemoryAttachmentRepository();
		$this->catalog = new InMemoryGifCatalog();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				'social' => ['instance.url' => 'https://social.example'],
			]),
			attachmentRepository: $this->attachments,
			blobStore: new LocalBlobStore($this->directory),
			gifCatalog: $this->catalog,
		);
	}

	protected function tearDown(): void
	{
		$this->remove($this->directory);
	}

	public function testSearchMatchesTitleAndSlugAndPaginates(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);

		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());
		$gifs->add('admin', 'mind-blown', 'Mind blown', $this->animatedGif());
		$gifs->add('admin', 'thumbs-up', 'Thumbs up', $this->animatedGif());

		$all = $gifs->search(null, 24, 0);
		self::assertSame(3, $all['total']);
		self::assertCount(3, $all['gifs']);

		$bySlug = $gifs->search('parrot', 24, 0);
		self::assertSame(1, $bySlug['total']);
		self::assertSame('party-parrot', $bySlug['gifs'][0]['slug']);
		self::assertSame('https://social.example/api/v1/gif/party-parrot', $bySlug['gifs'][0]['url']);

		$byTitle = $gifs->search('THUMBS', 24, 0);
		self::assertSame(1, $byTitle['total']);

		$page = $gifs->search(null, 2, 1);
		self::assertSame(3, $page['total']);
		self::assertCount(2, $page['gifs']);
	}

	public function testSearchSkipsEntriesWhoseAttachmentIsGone(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);

		$gifs->add('admin', 'kept', 'Kept', $this->animatedGif());
		$this->catalog->put(new Gif(
			'ghost',
			'Ghost',
			'att-missing',
			null,
			null,
			Time::parse('2026-11-11T10:00:00Z'),
		));

		$result = $gifs->search(null, 24, 0);

		self::assertSame(1, $result['total']);
		self::assertSame('kept', $result['gifs'][0]['slug']);
	}

	public function testAttachCopiesTheCatalogBytesForTheUser(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);

		$gif = $gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif(), 'Tenor', 'CC0');

		$attachment = $gifs->attach('alice', 'party-parrot', null);

		self::assertNotSame($gif->attachmentId, $attachment->id);
		self::assertSame('alice', $attachment->ownerId);
		// No description falls back to the catalog title, so a library picture
		// never arrives without alt text.
		self::assertSame('Party parrot', $attachment->altText);
		self::assertTrue($attachment->animated);
	}

	public function testAttachHonoursAnExplicitDescription(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());

		$attachment = $gifs->attach('alice', 'party-parrot', 'A parrot parties');

		self::assertSame('A parrot parties', $attachment->altText);
	}

	public function testRemovingTheCatalogEntryKeepsTheAttachedCopy(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());

		$attachment = $gifs->attach('alice', 'party-parrot', null);
		$gifs->remove('party-parrot');

		self::assertNull($this->catalog->find('party-parrot'));
		self::assertNotNull($this->attachments->find($attachment->id));
	}

	public function testAttachRejectsUnknownAndRemovedEntries(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);

		$this->expectException(GifNotFoundException::class);
		$gifs->attach('alice', 'nope', null);
	}

	public function testAttachRejectsAnEntryWhoseAttachmentWasDeleted(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$this->catalog->put(new Gif(
			'ghost',
			'Ghost',
			'att-missing',
			null,
			null,
			Time::parse('2026-11-11T10:00:00Z'),
		));

		$this->expectException(GifNotFoundException::class);
		$gifs->attach('alice', 'ghost', null);
	}

	public function testAddRejectsStillsMalformedAndOversizedBytes(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);

		// A still GIF is an image, not a picker picture.
		try {
			$gifs->add('admin', 'still', 'Still', $this->stillGif());
			self::fail('A still GIF must not join the catalog.');
		} catch (ValidationException $exception) {
			self::assertArrayHasKey('file', $exception->fields());
		}

		// Bytes that are not an image at all never reach the catalog.
		try {
			$gifs->add('admin', 'broken', 'Broken', 'this is not a gif');
			self::fail('Malformed bytes must not join the catalog.');
		} catch (ValidationException) {
		}

		// The media pipeline's size guard applies to catalog uploads too.
		$oversized = $this->animatedGif() . str_repeat("\x00", Attachment::MAX_BYTES);
		try {
			$gifs->add('admin', 'huge', 'Huge', $oversized);
			self::fail('Oversized bytes must not join the catalog.');
		} catch (ValidationException $exception) {
			self::assertArrayHasKey('file', $exception->fields());
		}

		self::assertSame([], $this->catalog->all());
	}

	public function testAddValidatesSlugTitleAndMetadataBeforeStoring(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);

		$cases = [
			['Bad Slug', 'Title', null, null],
			['ok-slug', '   ', null, null],
			['ok-slug', 'Title', str_repeat('a', 256), null],
			['ok-slug', 'Title', null, str_repeat('l', 65)],
		];
		foreach ($cases as [$slug, $title, $attribution, $license]) {
			try {
				$gifs->add('admin', $slug, $title, $this->animatedGif(), $attribution, $license);
				self::fail('Invalid catalog metadata must be rejected.');
			} catch (ValidationException) {
			}
		}

		self::assertSame([], $this->catalog->all());
		self::assertSame(0, $this->attachments->count());
	}

	public function testRemoveDropsTheEntryAndDiscardsItsAttachment(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gif = $gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());

		$gifs->remove('party-parrot');

		self::assertNull($this->catalog->find('party-parrot'));
		self::assertNull($this->attachments->find($gif->attachmentId));

		$this->expectException(GifNotFoundException::class);
		$gifs->remove('party-parrot');
	}

	/**
	 * A two-frame GIF89a: the media probe only calls a GIF animated when it
	 * carries more than one image descriptor.
	 */
	private function animatedGif(): string
	{
		$bytes = hex2bin(
			'47494638396101000100800000000000ffffff'
			. '2c0000000001000100000202440100'
			. '2c0000000001000100000202440100'
			. '3b',
		);
		self::assertIsString($bytes);

		return $bytes;
	}

	private function stillGif(): string
	{
		$bytes = hex2bin(
			'47494638396101000100800000000000ffffff'
			. '2c0000000001000100000202440100'
			. '3b',
		);
		self::assertIsString($bytes);

		return $bytes;
	}

	private function remove(string $path): void
	{
		if (!is_dir($path)) {
			return;
		}

		foreach (scandir($path) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}

			$full = $path . '/' . $entry;
			if (is_dir($full)) {
				$this->remove($full);
			} else {
				unlink($full);
			}
		}

		rmdir($path);
	}
}
