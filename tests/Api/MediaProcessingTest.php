<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Media\MediaProcessingException;
use AlohaSocial\Core\Platform\Media\MediaProcessor;
use AlohaSocial\Core\Platform\Media\ProcessedMedia;
use AlohaSocial\Core\Platform\Media\ProcessedRendition;
use AlohaSocial\Core\Platform\Media\ProbedMedia;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function is_array;
use function is_dir;
use function json_encode;
use function mkdir;
use function pack;
use function random_bytes;
use function rmdir;
use function scandir;
use function str_repeat;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * The media processing lifecycle end to end: pending upload, the worker
 * run, derived poster/renditions/captions, the HLS and range routes, the
 * polling status shape, failure, cancel, retry, privacy and the quota.
 */
final class MediaProcessingTest extends TestCase
{
	private string $directory;

	private LocalBlobStore $blobs;

	private InMemoryAttachmentRepository $attachments;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->directory = sys_get_temp_dir() . '/alohasocial-media-processing-' . bin2hex(random_bytes(8));
		mkdir($this->directory, 0o770, true);
		$this->blobs = new LocalBlobStore($this->directory);
		$this->attachments = new InMemoryAttachmentRepository();
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	protected function tearDown(): void
	{
		$this->remove($this->directory);
	}

	public function testAProcessedVideoExposesPosterRenditionsAndCaptions(): void
	{
		$app = $this->app(processor: new FakeMediaProcessor());
		$uploaded = $this->upload($app, $this->mp4(640, 360, 2), 'video/mp4', 'clip.mp4');
		self::assertSame(201, $uploaded->status, $uploaded->body);
		$attachment = $uploaded->decodedBody()['attachment'];
		self::assertSame('pending', $attachment['processing_state']);

		$status = $this->processingStatus($app, $attachment['id']);
		self::assertSame('pending', $status['state']);
		self::assertSame(0, $status['attempts']);
		self::assertNull($status['playlist_url']);
		self::assertNull($status['captions_url']);

		self::assertSame(1, $app->worker->runOnce());

		$status = $this->processingStatus($app, $attachment['id']);
		self::assertSame('ready', $status['state']);
		self::assertSame(1, $status['attempts']);
		self::assertSame(2, $status['renditions']);
		self::assertNotNull($status['playlist_url']);
		self::assertNotNull($status['captions_url']);

		$stored = $this->attachments->find($attachment['id']);
		self::assertNotNull($stored);
		self::assertSame('media/' . $attachment['id'] . '/poster.png', $stored->thumbnailKey);
		self::assertSame('media/' . $attachment['id'] . '/captions.vtt', $stored->captionsKey);
		self::assertSame('en', $stored->captionLanguage);

		self::assertSame([
			'media/' . $attachment['id'] . '/captions.vtt',
			'media/' . $attachment['id'] . '/original.mp4',
			'media/' . $attachment['id'] . '/poster.png',
			'media/' . $attachment['id'] . '/rendition-0.mp4',
			'media/' . $attachment['id'] . '/rendition-1.mp4',
		], $this->blobs->list('media/' . $attachment['id']));

		$poster = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'],
			query: ['variant' => 'thumbnail'],
		));
		self::assertSame(200, $poster->status);
		self::assertSame('fake-poster-bytes', $poster->body);
	}

	public function testTheMasterPlaylistRenditionsAndCaptionsAreServed(): void
	{
		$app = $this->app(processor: new FakeMediaProcessor());
		$attachment = $this->upload($app, $this->mp4(640, 360, 2), 'video/mp4', 'clip.mp4')
			->decodedBody()['attachment'];
		$app->worker->runOnce();

		$playlist = $app->handle(new Request('GET', '/api/v1/media/' . $attachment['id'] . '/playlist'));
		self::assertSame(200, $playlist->status);
		self::assertSame('application/vnd.apple.mpegurl', $playlist->header('Content-Type'));
		self::assertStringContainsString('#EXTM3U', $playlist->body);
		self::assertStringContainsString('#EXT-X-VERSION:7', $playlist->body);
		self::assertStringContainsString('#EXT-X-MEDIA:TYPE=SUBTITLES', $playlist->body);
		self::assertStringContainsString('BANDWIDTH=800000', $playlist->body);
		self::assertStringContainsString('RESOLUTION=640x360', $playlist->body);
		self::assertStringContainsString('/api/v1/media/' . $attachment['id'] . '/renditions/0', $playlist->body);
		self::assertStringContainsString('/api/v1/media/' . $attachment['id'] . '/renditions/1', $playlist->body);

		$rendition = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/renditions/0',
		));
		self::assertSame(200, $rendition->status);
		self::assertSame('application/vnd.apple.mpegurl', $rendition->header('Content-Type'));
		self::assertStringContainsString(
			'/api/v1/media/' . $attachment['id'] . '/renditions/0/media',
			$rendition->body,
		);
		self::assertStringNotContainsString('{media}', $rendition->body);

		$full = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/renditions/0/media',
		));
		self::assertSame(200, $full->status);
		self::assertSame('video/mp4', $full->header('Content-Type'));
		self::assertSame('bytes-0', $full->body);
		self::assertSame('bytes', $full->header('Accept-Ranges'));

		$partial = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/renditions/0/media',
			headers: ['Range' => 'bytes=0-4'],
		));
		self::assertSame(206, $partial->status);
		self::assertSame('bytes', $partial->body);
		self::assertSame('bytes 0-4/7', $partial->header('Content-Range'));

		$suffix = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/renditions/0/media',
			headers: ['Range' => 'bytes=-3'],
		));
		self::assertSame(206, $suffix->status);
		self::assertSame('s-0', $suffix->body);
		self::assertSame('bytes 4-6/7', $suffix->header('Content-Range'));

		$unsatisfiable = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/renditions/0/media',
			headers: ['Range' => 'bytes=99-100'],
		));
		self::assertSame(416, $unsatisfiable->status);
		self::assertSame('bytes */7', $unsatisfiable->header('Content-Range'));

		$missing = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/renditions/9',
		));
		self::assertSame(404, $missing->status);

		$captions = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/captions',
		));
		self::assertSame(200, $captions->status);
		self::assertSame('text/vtt; charset=utf-8', $captions->header('Content-Type'));
		self::assertStringContainsString('WEBVTT', $captions->body);
		self::assertStringContainsString('hello', $captions->body);
	}

	public function testAProcessingFailureIsReportedAndRetryable(): void
	{
		$app = $this->app(processor: new FailingMediaProcessor());
		$attachment = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'clip.mp4')
			->decodedBody()['attachment'];

		for ($i = 0; $i < 5; $i++) {
			$this->clock->advance(3700);
			$app->worker->runOnce();
		}

		$status = $this->processingStatus($app, $attachment['id']);
		self::assertSame('failed', $status['state']);
		self::assertSame('media_processing_failed', $status['error']);
		self::assertSame(5, $status['attempts']);
		self::assertNull($status['playlist_url']);

		// The original is still served: processing failure never removes bytes.
		$original = $app->handle(new Request('GET', $attachment['url']));
		self::assertSame(200, $original->status);

		// A non-owner cannot retry somebody else's video.
		$foreign = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/' . $attachment['id'] . '/processing/retry',
			userId: 'bob',
		));
		self::assertSame(404, $foreign->status);

		$retry = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/' . $attachment['id'] . '/processing/retry',
			userId: 'alice',
		));
		self::assertSame(200, $retry->status, $retry->body);
		self::assertSame('pending', $retry->decodedBody()['processing']['state']);
		self::assertSame(0, $retry->decodedBody()['processing']['attempts']);
	}

	public function testCancelStopsTheRunAndRetryStartsANewOne(): void
	{
		$app = $this->app(processor: new FakeMediaProcessor());
		$attachment = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'clip.mp4')
			->decodedBody()['attachment'];

		$cancel = $app->handle(new Request(
			method: 'DELETE',
			path: '/api/v1/media/' . $attachment['id'] . '/processing',
			userId: 'alice',
		));
		self::assertSame(200, $cancel->status, $cancel->body);
		self::assertSame('cancelled', $cancel->decodedBody()['processing']['state']);

		// The queued job re-reads the row and exits without doing work.
		self::assertSame(1, $app->worker->runOnce());
		self::assertSame('cancelled', $this->processingStatus($app, $attachment['id'])['state']);
		self::assertSame(0, $this->attachments->find($attachment['id'])?->processingAttempts);

		// Cancelling a cancelled attachment is a state error, not a no-op.
		$again = $app->handle(new Request(
			method: 'DELETE',
			path: '/api/v1/media/' . $attachment['id'] . '/processing',
			userId: 'alice',
		));
		self::assertSame(422, $again->status);

		$app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media/' . $attachment['id'] . '/processing/retry',
			userId: 'alice',
		));
		$app->worker->runOnce();

		self::assertSame('ready', $this->processingStatus($app, $attachment['id'])['state']);

		// A ready attachment cannot be cancelled or retried.
		foreach ([
			['DELETE', '/api/v1/media/' . $attachment['id'] . '/processing'],
			['POST', '/api/v1/media/' . $attachment['id'] . '/processing/retry'],
		] as [$method, $path]) {
			$response = $app->handle(new Request(method: $method, path: $path, userId: 'alice'));
			self::assertSame(422, $response->status, $method . ' ' . $path);
		}
	}

	public function testPrivateMediaHidesTheWholeProcessingSurface(): void
	{
		$app = $this->app(processor: new FakeMediaProcessor());
		$attachment = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'clip.mp4')
			->decodedBody()['attachment'];
		$app->worker->runOnce();

		$post = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => 'followers only clip',
				'visibility' => 'followers',
				'attachment_ids' => [$attachment['id']],
			], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $post->status, $post->body);

		foreach (['', '/status', '/playlist', '/renditions/0', '/renditions/0/media', '/captions'] as $suffix) {
			$anonymous = $app->handle(new Request('GET', '/api/v1/media/' . $attachment['id'] . $suffix));
			self::assertSame(404, $anonymous->status, 'anonymous ' . $suffix);

			$stranger = $app->handle(new Request(
				method: 'GET',
				path: '/api/v1/media/' . $attachment['id'] . $suffix,
				userId: 'bob',
			));
			self::assertSame(404, $stranger->status, 'stranger ' . $suffix);
		}

		$author = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/status',
			userId: 'alice',
		));
		self::assertSame(200, $author->status);
		self::assertSame('ready', $author->decodedBody()['processing']['state']);

		$private = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $attachment['id'] . '/playlist',
			userId: 'alice',
		));
		self::assertSame('private, no-store', $private->header('Cache-Control'));
	}

	public function testAHostWithoutAProcessorFinishesReadyWithNoLadder(): void
	{
		$app = $this->app();
		$attachment = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'clip.mp4')
			->decodedBody()['attachment'];

		self::assertSame('ready', $attachment['processing_state']);
		self::assertSame(0, $app->queue->pendingCount());

		$status = $this->processingStatus($app, $attachment['id']);
		self::assertSame('ready', $status['state']);
		self::assertSame(0, $status['renditions']);
		self::assertNull($status['playlist_url']);

		foreach (['/playlist', '/renditions/0', '/captions'] as $suffix) {
			$response = $app->handle(new Request('GET', '/api/v1/media/' . $attachment['id'] . $suffix));
			self::assertSame(404, $response->status, $suffix);
		}
	}

	public function testTheOwnerVideoQuotaIsEnforced(): void
	{
		$app = $this->app(
			processor: new FakeMediaProcessor(),
			config: ['social' => ['media.owner_video_quota_bytes' => '300']],
		);

		$first = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'one.mp4');
		self::assertSame(201, $first->status, $first->body);

		$second = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'two.mp4');
		self::assertSame(422, $second->status);
		self::assertSame('validation_failed', $second->decodedBody()['error']['code']);
		self::assertSame(
			'The account video storage quota is exhausted.',
			$second->decodedBody()['error']['fields']['file'],
		);

		// The quota is per owner: bob still has his own allowance.
		$other = $this->upload($app, $this->mp4(320, 180, 1), 'video/mp4', 'three.mp4', 'bob');
		self::assertSame(201, $other->status, $other->body);
	}

	/**
	 * @param array<string, array<string, string>> $config
	 */
	private function app(
		?MediaProcessor $processor = null,
		array $config = [],
	): Application {
		$social = [
			'instance.url' => 'https://social.example',
			'mastodon.api' => 'true',
			'mastodon.prefix' => '/api/mastodon/v1',
		];
		foreach ($config['social'] ?? [] as $key => $value) {
			$social[$key] = $value;
		}

		return Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig(['social' => $social]),
			attachmentRepository: $this->attachments,
			blobStore: $this->blobs,
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			mediaProcessor: $processor,
		);
	}

	private function processingStatus(Application $app, string $id, string $userId = 'alice'): array
	{
		$response = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $id . '/status',
			userId: $userId,
		));
		self::assertSame(200, $response->status, $response->body);

		$processing = $response->decodedBody()['processing'];
		self::assertIsArray($processing);

		return $processing;
	}

	private function upload(
		Application $app,
		string $bytes,
		string $mimeType,
		string $filename,
		string $userId = 'alice',
	): Response {
		$boundary = '----AlohaSocial' . bin2hex(random_bytes(8));
		$body = '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="file"; filename="' . $filename . "\"\r\n"
			. 'Content-Type: ' . $mimeType . "\r\n\r\n"
			. $bytes . "\r\n"
			. '--' . $boundary . "--\r\n";

		return $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media',
			headers: ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
			body: $body,
			userId: $userId,
		));
	}

	private function mp4(int $width, int $height, int $duration): string
	{
		$ftyp = pack('N', 24) . 'ftyp' . 'isom' . pack('N', 512) . 'isomiso2';

		$mvhd = pack('N', 0)
			. pack('N', 0)
			. pack('N', 0)
			. pack('N', 1000)
			. pack('N', $duration * 1000)
			. pack('N', 0x00010000)
			. pack('n', 0x0100)
			. str_repeat("\0", 10)
			. str_repeat("\0", 36)
			. str_repeat("\0", 24)
			. pack('N', 2);
		$mvhd = pack('N', 8 + strlen($mvhd)) . 'mvhd' . $mvhd;

		$tkhd = pack('N', 0)
			. pack('N', 0)
			. pack('N', 0)
			. pack('N', 1)
			. pack('N', 0)
			. pack('N', $duration * 1000)
			. str_repeat("\0", 8)
			. pack('n', 0)
			. pack('n', 0)
			. pack('n', 0x0100)
			. pack('n', 0)
			. str_repeat("\0", 36)
			. pack('N', $width << 16)
			. pack('N', $height << 16);
		$tkhd = pack('N', 8 + strlen($tkhd)) . 'tkhd' . $tkhd;
		$trak = pack('N', 8 + strlen($tkhd)) . 'trak' . $tkhd;

		$moov = pack('N', 8 + strlen($mvhd) + strlen($trak)) . 'moov' . $mvhd . $trak;

		return $ftyp . $moov;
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

/**
 * A deterministic stand-in for the host ffmpeg worker: a poster, two rungs
 * and an English caption track.
 */
final class FakeMediaProcessor implements MediaProcessor
{
	public function process(string $sourceBytes, ProbedMedia $source): ProcessedMedia
	{
		return new ProcessedMedia(
			posterMimeType: 'image/png',
			posterBytes: 'fake-poster-bytes',
			renditions: [
				new ProcessedRendition(
					playlist: "#EXTM3U\n#EXT-X-TARGETDURATION:4\n#EXTINF:4.0,\n{media}\n#EXT-X-ENDLIST\n",
					bytes: 'bytes-0',
					mimeType: 'video/mp4',
					width: 640,
					height: 360,
					bandwidth: 800_000,
				),
				new ProcessedRendition(
					playlist: "#EXTM3U\n#EXT-X-TARGETDURATION:4\n#EXTINF:4.0,\n{media}\n#EXT-X-ENDLIST\n",
					bytes: 'bytes-1',
					mimeType: 'video/mp4',
					width: 320,
					height: 180,
					bandwidth: 400_000,
				),
			],
			captions: "WEBVTT\n\n00:00.000 --> 00:02.000\nhello\n",
			captionLanguage: 'en',
		);
	}
}

final class FailingMediaProcessor implements MediaProcessor
{
	public function process(string $sourceBytes, ProbedMedia $source): ProcessedMedia
	{
		throw new MediaProcessingException('decode_failed');
	}
}
