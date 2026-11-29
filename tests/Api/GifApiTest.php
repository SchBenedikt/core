<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Gif\Gif;
use AlohaSocial\Core\Domain\Gif\InMemoryGifCatalog;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function hex2bin;
use function is_dir;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;
use const JSON_THROW_ON_ERROR;

/**
 * The curated GIF catalog routes: the composer picker listing, the stable
 * per-slug image route and the copy-on-attach media endpoint.
 */
final class GifApiTest extends TestCase
{
	private string $directory;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryGifCatalog $catalog;

	private Application $app;

	protected function setUp(): void
	{
		$this->directory = sys_get_temp_dir() . '/alohasocial-gifapi-' . bin2hex(random_bytes(8));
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

	public function testCatalogRequiresASignedInViewer(): void
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/gifs'));

		self::assertSame(401, $response->status);
	}

	public function testCatalogListsEntriesWithAttribution(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif(), 'Tenor', 'CC0');
		$gifs->add('admin', 'mind-blown', 'Mind blown', $this->animatedGif());

		$response = $this->app->handle(new Request('GET', '/api/v1/gifs', [], [], '', [], null, 'alice'));

		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertSame(2, $body['total']);
		self::assertCount(2, $body['gifs']);

		$bySlug = [];
		foreach ($body['gifs'] as $entry) {
			$bySlug[$entry['slug']] = $entry;
		}

		$parrot = $bySlug['party-parrot'];
		self::assertSame('Party parrot', $parrot['title']);
		self::assertSame('https://social.example/api/v1/gif/party-parrot', $parrot['url']);
		self::assertSame('gifv', $parrot['media_type']);
		self::assertSame('image/gif', $parrot['mime_type']);
		self::assertTrue($parrot['animated']);
		self::assertSame('Tenor', $parrot['attribution']);
		self::assertSame('CC0', $parrot['license']);

		self::assertSame(['Tenor'], $body['attribution']);
	}

	public function testCatalogSearchFiltersAndPaginates(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());
		$gifs->add('admin', 'mind-blown', 'Mind blown', $this->animatedGif());
		$gifs->add('admin', 'thumbs-up', 'Thumbs up', $this->animatedGif());

		$search = $this->app->handle(new Request(
			'GET',
			'/api/v1/gifs',
			['q' => 'blown', 'limit' => '1', 'offset' => '0'],
			[],
			'',
			[],
			null,
			'alice',
		));

		self::assertSame(200, $search->status);
		self::assertSame(1, $search->decodedBody()['total']);
		self::assertSame('mind-blown', $search->decodedBody()['gifs'][0]['slug']);

		$page = $this->app->handle(new Request(
			'GET',
			'/api/v1/gifs',
			['limit' => '2', 'offset' => '2'],
			[],
			'',
			[],
			null,
			'alice',
		));
		self::assertSame(3, $page->decodedBody()['total']);
		self::assertCount(1, $page->decodedBody()['gifs']);
	}

	public function testCatalogOmitsEntriesWhoseAttachmentWasRemoved(): void
	{
		$this->catalog->put(new Gif(
			'ghost',
			'Ghost',
			'att-missing',
			null,
			null,
			Time::parse('2026-11-11T10:00:00Z'),
		));

		$response = $this->app->handle(new Request('GET', '/api/v1/gifs', [], [], '', [], null, 'alice'));

		self::assertSame(200, $response->status);
		self::assertSame(0, $response->decodedBody()['total']);
	}

	public function testGifImageServesTheCatalogBytes(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());

		$response = $this->app->handle(new Request('GET', '/api/v1/gif/party-parrot'));

		self::assertSame(200, $response->status);
		self::assertSame('image/gif', $response->header('Content-Type'));
		self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
		self::assertSame('public, max-age=86400', $response->header('Cache-Control'));
		self::assertSame($this->animatedGif(), $response->body);
	}

	public function testGifImage404sUnknownSlugsAndRemovedAssets(): void
	{
		$this->catalog->put(new Gif(
			'ghost',
			'Ghost',
			'att-missing',
			null,
			null,
			Time::parse('2026-11-11T10:00:00Z'),
		));

		foreach (['/api/v1/gif/nope', '/api/v1/gif/ghost'] as $path) {
			$response = $this->app->handle(new Request('GET', $path));
			self::assertSame(404, $response->status, $path);
		}
	}

	public function testFromGifAttachesACopyOwnedByTheComposer(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gif = $gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif(), 'Tenor');

		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/from-gif',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['slug' => 'party-parrot'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $response->status, $response->body);
		$attachment = $response->decodedBody()['attachment'];
		self::assertNotSame($gif->attachmentId, $attachment['id']);
		self::assertSame('gifv', $attachment['media_type']);
		self::assertSame('Party parrot', $attachment['alt_text']);

		$stored = $this->attachments->find($attachment['id']);
		self::assertNotNull($stored);
		self::assertSame('alice', $stored->ownerId);
	}

	public function testFromGifHonoursADescription(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());

		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/from-gif',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['slug' => 'party-parrot', 'description' => 'My alt text'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $response->status);
		self::assertSame('My alt text', $response->decodedBody()['attachment']['alt_text']);
	}

	public function testFromGifKeepsTheCopyWhenTheEntryIsRemoved(): void
	{
		$gifs = $this->app->gifs;
		self::assertNotNull($gifs);
		$gifs->add('admin', 'party-parrot', 'Party parrot', $this->animatedGif());

		$attached = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/from-gif',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['slug' => 'party-parrot'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		$attachmentId = $attached->decodedBody()['attachment']['id'];

		// An administrator retiring the catalog entry must not empty a post
		// that already attached the picture.
		$gifs->remove('party-parrot');

		$media = $this->app->handle(new Request('GET', '/api/v1/media/' . $attachmentId));
		self::assertSame(200, $media->status);
		self::assertSame($this->animatedGif(), $media->body);
	}

	public function testFromGifRequiresAuthAndAValidSlug(): void
	{
		$anonymous = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/from-gif',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['slug' => 'party-parrot'], JSON_THROW_ON_ERROR),
		));
		self::assertSame(401, $anonymous->status);

		$missing = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/from-gif',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(422, $missing->status);

		$unknown = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/from-gif',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['slug' => 'nope'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(404, $unknown->status);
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
