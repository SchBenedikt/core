<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use AlohaSocial\Core\Domain\Emoji\InMemoryEmojiCatalog;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefill;
use function imagepng;
use function imagedestroy;
use function is_dir;
use function is_string;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

/**
 * The instance emoji catalog routes: picker listing, stable image URLs and
 * the Mastodon compatibility projections.
 */
final class EmojiApiTest extends TestCase
{
	private string $directory;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryEmojiCatalog $catalog;

	private Application $app;

	protected function setUp(): void
	{
		$this->directory = sys_get_temp_dir() . '/alohasocial-emoji-' . bin2hex(random_bytes(8));
		mkdir($this->directory, 0o770, true);
		$this->attachments = new InMemoryAttachmentRepository();
		$this->catalog = new InMemoryEmojiCatalog();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				'social' => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			attachmentRepository: $this->attachments,
			blobStore: new LocalBlobStore($this->directory),
			emojiCatalog: $this->catalog,
		);
	}

	protected function tearDown(): void
	{
		$this->remove($this->directory);
	}

	public function testCatalogListsOnlyPickerVisibleEmoji(): void
	{
		$this->catalog->put(new CustomEmoji('wave', 'gestures', true, 'att-1'));
		$this->catalog->put(new CustomEmoji('secret', null, false, 'att-2'));

		$response = $this->app->handle(new Request('GET', '/api/v1/custom_emojis'));

		self::assertSame(200, $response->status);
		$emojis = $response->decodedBody()['emojis'];
		self::assertCount(1, $emojis);
		self::assertSame('wave', $emojis[0]['shortcode']);
		self::assertSame('gestures', $emojis[0]['category']);
		self::assertSame('https://social.example/api/v1/emoji/wave', $emojis[0]['url']);
		self::assertTrue($emojis[0]['visible_in_picker']);
	}

	public function testEmojiImageServesBytesForHiddenEmojiToo(): void
	{
		$uploaded = $this->upload($this->png(64, 64))->decodedBody()['attachment'];
		$this->catalog->put(new CustomEmoji('secret', null, false, $uploaded['id']));

		// Picker-hidden does not mean unrenderable: posts that already carry
		// `:secret:` still resolve to the icon.
		$response = $this->app->handle(new Request('GET', '/api/v1/emoji/secret'));

		self::assertSame(200, $response->status);
		self::assertSame('image/png', $response->header('Content-Type'));
		self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
		self::assertSame('public, max-age=86400', $response->header('Cache-Control'));
		self::assertNotSame('', $response->body);
	}

	public function testEmojiImageIsStablePerShortcodeAnd404sUnknown(): void
	{
		$uploaded = $this->upload($this->png(32, 32))->decodedBody()['attachment'];
		$this->catalog->put(new CustomEmoji('wave', null, true, $uploaded['id']));

		$first = $this->app->handle(new Request('GET', '/api/v1/emoji/wave'));
		$second = $this->app->handle(new Request('GET', '/api/v1/emoji/wave'));

		self::assertSame(200, $first->status);
		self::assertSame($first->body, $second->body);
		self::assertSame($first->header('Content-Type'), $second->header('Content-Type'));

		$missing = $this->app->handle(new Request('GET', '/api/v1/emoji/nope'));
		self::assertSame(404, $missing->status);
	}

	public function testEmojiImageRequiresTheCatalogAttachmentToExist(): void
	{
		$this->catalog->put(new CustomEmoji('ghost', null, true, 'att-missing'));

		$response = $this->app->handle(new Request('GET', '/api/v1/emoji/ghost'));

		self::assertSame(404, $response->status);
	}

	public function testMastodonCustomEmojisListsTheWholeCatalogWithFlags(): void
	{
		$this->catalog->put(new CustomEmoji('wave', 'gestures', true, 'att-1'));
		$this->catalog->put(new CustomEmoji('secret', null, false, 'att-2'));

		foreach (['/api/mastodon/v1/custom_emojis', '/api/mastodon/v1/instance/custom_emojis'] as $path) {
			$response = $this->app->handle(new Request('GET', $path));

			self::assertSame(200, $response->status, $path);
			$body = $response->body;
			self::assertIsString($body);
			$decoded = json_decode($body, true);
			self::assertIsArray($decoded);
			self::assertCount(2, $decoded);

			$byShortcode = [];
			foreach ($decoded as $entry) {
				$byShortcode[$entry['shortcode']] = $entry;
			}
			self::assertTrue($byShortcode['wave']['visible_in_picker']);
			self::assertFalse($byShortcode['secret']['visible_in_picker']);
			self::assertSame('https://social.example/api/v1/emoji/wave', $byShortcode['wave']['url']);
		}
	}

	public function testMastodonStatusProjectsCatalogEmoji(): void
	{
		$uploaded = $this->upload($this->png(48, 48))->decodedBody()['attachment'];
		$this->catalog->put(new CustomEmoji('wave', null, true, $uploaded['id']));

		$post = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'hello :wave: :unknown:'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $post->status);
		$postId = $post->decodedBody()['post']['id'];

		$status = $this->app->handle(new Request('GET', '/api/mastodon/v1/statuses/' . $postId));
		self::assertSame(200, $status->status);

		$emojis = $status->decodedBody()['emojis'];
		self::assertCount(1, $emojis);
		self::assertSame('wave', $emojis[0]['shortcode']);
		self::assertSame('https://social.example/api/v1/emoji/wave', $emojis[0]['url']);
	}

	public function testHiddenEmojiStillRenderInStatuses(): void
	{
		$uploaded = $this->upload($this->png(48, 48))->decodedBody()['attachment'];
		$this->catalog->put(new CustomEmoji('secret', null, false, $uploaded['id']));

		$post = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'hidden :secret: still renders'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $post->status);

		$status = $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $post->decodedBody()['post']['id'],
		));
		self::assertSame(200, $status->status);

		$emojis = $status->decodedBody()['emojis'];
		self::assertCount(1, $emojis);
		self::assertSame('secret', $emojis[0]['shortcode']);
		self::assertFalse($emojis[0]['visible_in_picker']);
		self::assertSame('https://social.example/api/v1/emoji/secret', $emojis[0]['url']);
	}

	private function upload(string $bytes): Response
	{
		$boundary = '----AlohaSocial' . bin2hex(random_bytes(8));
		$body = '--' . $boundary . "\r\n"
			. "Content-Disposition: form-data; name=\"file\"; filename=\"emoji.png\"\r\n"
			. "Content-Type: image/png\r\n\r\n"
			. $bytes . "\r\n"
			. '--' . $boundary . "--\r\n";

		return $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media',
			headers: ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
			body: $body,
			userId: 'alice',
		));
	}

	private function png(int $width, int $height): string
	{
		$image = imagecreatetruecolor($width, $height);
		self::assertNotFalse($image);
		$color = imagecolorallocate($image, 200, 120, 20);
		imagefill($image, 0, 0, $color);

		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();
		imagedestroy($image);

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
