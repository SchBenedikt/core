<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEmojiRepository;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\Federation\RemoteMediaFetcher;
use AlohaSocial\Core\Service\Federation\RemoteMediaService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefill;
use function imagepng;
use function imagedestroy;
use function ob_get_clean;
use function ob_start;

/**
 * Emoji tag import on the remote media path: verified names, safe https
 * icons, sniffed bytes and per-activity shortcode isolation.
 */
final class RemoteMediaServiceEmojiTest extends TestCase
{
	private FakeHttpClient $http;

	private InMemoryRemoteEmojiRepository $emojis;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryAttachmentRepository $attachments;

	private RemoteMediaService $service;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->emojis = new InMemoryRemoteEmojiRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->attachments = new InMemoryAttachmentRepository();

		$config = new ArrayConfig([
			'social' => [
				'instance.url' => 'https://social.example',
			],
		]);
		$clock = new FrozenClock(Time::parse('2026-11-29T12:00:00Z'));

		$media = new MediaService(
			attachments: $this->attachments,
			posts: new InMemoryPostRepository(),
			blobs: new InMemoryBlobStore(),
			images: new GdImageProcessor(),
			config: $config,
			clock: $clock,
			ids: new RandomIdGenerator(),
		);

		$fetcher = new RemoteMediaFetcher(
			$this->http,
			new TestHostResolver([
				'emoji.one.example' => ['93.184.216.34'],
				'emoji.two.example' => ['93.184.216.35'],
			]),
			$config,
		);

		$this->service = new RemoteMediaService(
			$fetcher,
			$media,
			$this->remotePosts,
			new NullLogger(),
			new InMemoryJobQueue($clock, new RandomIdGenerator()),
			$this->emojis,
		);
	}

	public function testAnEmojiTagImportsItsIconThroughTheMediaPipeline(): void
	{
		$post = $this->post('act-1');
		$this->remotePosts->insert($post);
		$this->http->queueResponse(new HttpResponse(200, ['content-type' => 'image/png'], $this->png()));

		$this->service->import($post, [
			'tag' => [[
				'type' => 'Emoji',
				'name' => ':wave@one.example:',
				'icon' => ['type' => 'Image', 'url' => 'https://emoji.one.example/wave.png'],
			]],
		]);

		$tags = $this->emojis->forActivity('act-1');
		self::assertCount(1, $tags);
		self::assertSame(':wave@one.example:', $tags[0]->name);
		self::assertSame('one.example', $tags[0]->host);
		self::assertNotNull($tags[0]->attachmentId);

		// The icon was fetched once, stored as an attachment owned by the
		// remote actor, and deduplicated by its source URL.
		self::assertCount(1, $this->http->requests);
		$attachment = $this->attachments->findBySourceUrl('https://emoji.one.example/wave.png');
		self::assertNotNull($attachment);
		self::assertSame('image/png', $attachment->mimeType);
		self::assertSame('wave@one.example', $attachment->altText);
	}

	public function testAMaliciousIconUrlIsNeverFetched(): void
	{
		$post = $this->post('act-2');
		$this->remotePosts->insert($post);

		$this->service->import($post, [
			'tag' => [
				// Plain http is not a safe emoji icon.
				['type' => 'Emoji', 'name' => ':insecure:', 'icon' => ['url' => 'http://emoji.one.example/x.png']],
				// Userinfo smuggling is not a safe emoji icon.
				['type' => 'Emoji', 'name' => ':creds:', 'icon' => ['url' => 'https://user:pw@emoji.one.example/x.png']],
				// Not an emoji tag at all.
				['type' => 'Mention', 'name' => '@bob', 'icon' => ['url' => 'https://emoji.one.example/bob.png']],
			],
		]);

		self::assertSame([], $this->http->requests);
		self::assertSame([], $this->emojis->forActivity('act-2'));
	}

	public function testAnIconThatFailsImageValidationKeepsMetadataWithoutAnAttachment(): void
	{
		$post = $this->post('act-3');
		$this->remotePosts->insert($post);
		// Declared and served as PNG, but the bytes are not an image.
		$this->http->queueResponse(new HttpResponse(200, ['content-type' => 'image/png'], 'not an image'));

		$this->service->import($post, [
			'tag' => [[
				'type' => 'Emoji',
				'name' => ':fake:',
				'icon' => ['url' => 'https://emoji.one.example/fake.png'],
			]],
		]);

		$tags = $this->emojis->forActivity('act-3');
		self::assertCount(1, $tags);
		self::assertSame(':fake:', $tags[0]->name);
		// No local copy means projections omit the emoji instead of
		// hotlinking the origin.
		self::assertNull($tags[0]->attachmentId);
	}

	public function testTheSameShortcodeOnTwoOriginsStaysIsolated(): void
	{
		$postA = $this->post('act-a');
		$postB = $this->post('act-b');
		$this->remotePosts->insert($postA);
		$this->remotePosts->insert($postB);

		$this->http->queueResponse(new HttpResponse(200, ['content-type' => 'image/png'], $this->png(10, 10)));
		$this->http->queueResponse(new HttpResponse(200, ['content-type' => 'image/png'], $this->png(20, 20)));

		$this->service->import($postA, [
			'tag' => [[
				'type' => 'Emoji',
				'name' => ':wave:',
				'icon' => ['url' => 'https://emoji.one.example/wave.png'],
			]],
		]);
		$this->service->import($postB, [
			'tag' => [[
				'type' => 'Emoji',
				'name' => ':wave:',
				'icon' => ['url' => 'https://emoji.two.example/wave.png'],
			]],
		]);

		$tagsA = $this->emojis->forActivity('act-a');
		$tagsB = $this->emojis->forActivity('act-b');

		self::assertCount(1, $tagsA);
		self::assertCount(1, $tagsB);
		self::assertNotSame($tagsA[0]->attachmentId, $tagsB[0]->attachmentId);
		self::assertSame('emoji.one.example', $tagsA[0]->host);
		self::assertSame('emoji.two.example', $tagsB[0]->host);
	}

	private function post(string $activityId): RemotePost
	{
		return new RemotePost(
			activityId: $activityId,
			objectId: 'https://remote.example/objects/' . $activityId,
			actorId: 'https://remote.example/actors/alice',
			kind: RemotePostKind::Post,
			content: 'hello :wave:',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-29T10:00:00Z'),
		);
	}

	private function png(int $width = 8, int $height = 8): string
	{
		$image = imagecreatetruecolor($width, $height);
		self::assertNotFalse($image);
		imagefill($image, 0, 0, imagecolorallocate($image, 10, 200, 90));

		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();
		imagedestroy($image);

		self::assertIsString($bytes);

		return $bytes;
	}
}
