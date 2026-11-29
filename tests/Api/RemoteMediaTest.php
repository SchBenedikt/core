<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use AlohaSocial\Core\Tests\Support\FailingRemotePostLinkRepository;
use AlohaSocial\Core\Tests\Support\LocalHttpClient;
use AlohaSocial\Core\Tests\Support\RecordingLogger;
use AlohaSocial\Core\Tests\Support\RemoteMediaServer;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

use function array_column;
use function bin2hex;
use function file_put_contents;
use function getimagesizefromstring;
use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagedestroy;
use function imagefill;
use function imagepng;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function random_bytes;
use function scandir;
use function str_contains;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * The full inbound path over a real local HTTP server:
 * signed Inbox -> guarded fetch -> existing image validation/storage ->
 * remote-post link -> home timeline with local URLs and alt text.
 */
final class RemoteMediaTest extends TestCase
{
	private const BOB = 'https://remote.example/users/bob';

	private const BOB_KEY = 'https://remote.example/users/bob#main-key';

	private const BOB_INBOX = 'https://remote.example/users/bob/inbox';

	private const CAROL = 'https://remote.example/users/carol';

	private const CAROL_KEY = 'https://remote.example/users/carol#main-key';

	private const CAROL_INBOX = 'https://remote.example/users/carol/inbox';

	private const MEDIA_HOST = 'http://media.remote.example';

	private static RemoteMediaServer $server;

	private static RsaKeyPair $remoteKey;

	private static RsaKeyPair $carolKey;

	private static RsaKeyPair $localKey;

	private FrozenClock $clock;

	private InMemoryFollowingRepository $following;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryRemotePostRepository $remotePosts;

	private LocalBlobStore $blobs;

	private LocalHttpClient $http;

	private RecordingLogger $logger;

	private string $directory;

	public static function setUpBeforeClass(): void
	{
		self::$server = new RemoteMediaServer();
		self::$remoteKey = RsaKeyPair::generate();
		self::$carolKey = RsaKeyPair::generate();
		self::$localKey = RsaKeyPair::generate();
	}

	public static function tearDownAfterClass(): void
	{
		self::$server->stop();
	}

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->following = new InMemoryFollowingRepository();
		$this->following->insert(new FollowedActor(
			'f1',
			'alice',
			self::BOB,
			self::BOB_INBOX,
			Time::parse('2026-11-11T09:00:00Z'),
		));

		$this->directory = sys_get_temp_dir() . '/alohasocial-remote-blobs-' . bin2hex(random_bytes(8));
		mkdir($this->directory, 0o770, true);
		$this->attachments = new InMemoryAttachmentRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->blobs = new LocalBlobStore($this->directory);
		$this->http = new LocalHttpClient(self::$server->baseUrl);
		$this->logger = new RecordingLogger();
	}

	protected function tearDown(): void
	{
		$this->remove($this->directory);
	}

	public function testAnIncomingPostStoresOriginalThumbnailAltTextAndLocalUrl(): void
	{
		$app = $this->app();

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/create-image',
			'https://remote.example/notes/image',
			'with a remote picture',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png',
				'mediaType' => 'image/png',
				'name' => 'A blue test image',
			]],
		));

		self::assertSame(202, $response->status);

		// Media import is queued, not inline: the worker performs the fetch.
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('with a remote picture', $posts[0]['content']);
		self::assertCount(1, $posts[0]['attachments']);

		$shape = $posts[0]['attachments'][0];
		self::assertSame('A blue test image', $shape['alt_text']);
		self::assertSame('image/png', $shape['mime_type']);
		self::assertStringStartsWith('https://social.example/api/v1/media/', $shape['url']);
		self::assertStringEndsWith('?variant=thumbnail', $shape['thumbnail_url']);

		$stored = $this->attachments->find($shape['id']);
		self::assertNotNull($stored);
		self::assertSame(self::MEDIA_HOST . '/image.png', $stored->sourceUrl);
		self::assertCount(2, $this->blobs->list('media/' . $shape['id']));
		self::assertCount(1, $this->http->requests);

		$original = $app->handle(new Request('GET', $shape['url']));
		self::assertSame(200, $original->status);
		self::assertSame('image/png', $original->header('Content-Type'));
		self::assertSame(self::$server->fixtureBytes, $original->body);

		$thumbnail = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $shape['id'],
			query: ['variant' => 'thumbnail'],
		));
		self::assertSame(200, $thumbnail->status);
		$thumbnailInfo = getimagesizefromstring($thumbnail->body);
		self::assertIsArray($thumbnailInfo);
		self::assertLessThanOrEqual(640, $thumbnailInfo[0]);
		self::assertLessThanOrEqual(640, $thumbnailInfo[1]);
	}

	public function testASingularAttachmentFieldIsImportedLikeThePlural(): void
	{
		$app = $this->app();

		// Mastodon and this core's own outbound notes carry `attachment`;
		// the plural-only reader used to drop every one of those images.
		$activity = $this->create(
			'https://remote.example/activities/create-singular',
			'https://remote.example/notes/singular',
			'with a singular attachment',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?singular',
				'mediaType' => 'image/png',
				'name' => 'Singular field image',
			]],
		);
		$activity['object']['attachment'] = $activity['object']['attachments'];
		unset($activity['object']['attachments']);

		$response = $this->deliver($app, $activity);

		self::assertSame(202, $response->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame('Singular field image', $posts[0]['attachments'][0]['alt_text']);
		self::assertSame(1, $this->attachments->count());
	}

	public function testASingleAttachmentObjectIsTreatedAsAListOfOne(): void
	{
		$app = $this->app();

		$activity = $this->create(
			'https://remote.example/activities/create-one-object',
			'https://remote.example/notes/one-object',
			'with one attachment object',
			'2026-11-11T10:01:00Z',
		);
		$activity['object']['attachment'] = [
			'type' => 'Image',
			'url' => self::MEDIA_HOST . '/image.png?one-object',
			'mediaType' => 'image/png',
		];

		$response = $this->deliver($app, $activity);

		self::assertSame(202, $response->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame(1, $this->attachments->count());
	}

	public function testRepeatedRemoteUrlsReuseOneLocalAttachment(): void
	{
		$app = $this->app();

		foreach (['one', 'two'] as $suffix) {
			$response = $this->deliver($app, $this->create(
				'https://remote.example/activities/create-' . $suffix,
				'https://remote.example/notes/' . $suffix,
				'post ' . $suffix,
				'2026-11-11T10:01:00Z',
				[[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png',
					'mediaType' => 'image/png',
					'name' => 'same picture',
				]],
			));
			self::assertSame(202, $response->status);
		}

		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(2, $posts);
		self::assertSame($posts[0]['attachments'][0]['id'], $posts[1]['attachments'][0]['id']);
		self::assertCount(1, $this->attachments->findMany(array_column($posts[0]['attachments'], 'id')));
		self::assertCount(1, $this->http->requests);
		self::assertCount(2, $this->blobs->list('media/' . $posts[0]['attachments'][0]['id']));
	}

	public function testAnUpdateThatAddsMediaImportsIt(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-plain',
			'https://remote.example/notes/plain',
			'words only',
			'2026-11-11T10:01:00Z',
		))->status);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame([], $posts[0]['attachments'] ?? []);

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-media',
			'https://remote.example/notes/plain',
			'words and a picture',
			'2026-11-11T10:05:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png',
				'mediaType' => 'image/png',
				'name' => 'Added by the edit',
			]],
		))->status);

		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('words and a picture', $posts[0]['content']);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame('Added by the edit', $posts[0]['attachments'][0]['alt_text']);
		self::assertSame(1, $this->attachments->count());
	}

	public function testBackfillImportsMediaForAnExistingHistoricalPostAndIsIdempotent(): void
	{
		$disabled = new ArrayConfig([
			'social' => [
				'instance.url' => 'https://social.example',
				'media.remote_fetch' => 'false',
			],
		]);

		$first = $this->app($disabled);
		self::assertNotNull($first->backfill);
		$stored = $first->backfill->backfill(self::BOB, 'https://remote.example/users/bob/outbox');
		self::assertSame(1, $stored->stored);
		self::assertSame(0, $this->attachments->count());
		self::assertSame([], $this->blobs->list('media'));
		// The outbox page plus the one actor-document fetch that resolves the
		// advertised followers collection; no media was requested.
		self::assertCount(2, $this->http->requests);

		$second = $this->app();
		self::assertNotNull($second->backfill);
		$repaired = $second->backfill->backfill(self::BOB, 'https://remote.example/users/bob/outbox');
		self::assertSame(0, $repaired->stored);
		self::assertSame(1, $repaired->duplicates);

		$posts = $this->feed($second)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		$shape = $posts[0]['attachments'][0];
		self::assertSame('A historical test image', $shape['alt_text']);
		self::assertStringStartsWith('https://social.example/api/v1/media/', $shape['url']);
		self::assertStringEndsWith('?variant=thumbnail', $shape['thumbnail_url']);

		$storedAttachment = $this->attachments->find($shape['id']);
		self::assertNotNull($storedAttachment);
		self::assertSame(self::MEDIA_HOST . '/image.png', $storedAttachment->sourceUrl);
		self::assertSame(1, $this->attachments->count());
		self::assertCount(2, $this->blobs->list('media/' . $shape['id']));

		$mediaRequests = 0;
		foreach ($this->http->requests as $url) {
			if (str_contains($url, '/image.png')) {
				++$mediaRequests;
			}
		}
		self::assertSame(1, $mediaRequests);

		$again = $second->backfill->backfill(self::BOB, 'https://remote.example/users/bob/outbox');
		self::assertSame(1, $again->duplicates);
		self::assertSame(1, $this->attachments->count());
		$mediaRequestsAfterRepeat = 0;
		foreach ($this->http->requests as $url) {
			if (str_contains($url, '/image.png')) {
				++$mediaRequestsAfterRepeat;
			}
		}
		self::assertSame(1, $mediaRequestsAfterRepeat);
	}

	public function testBackfillImportsMediaFromAnEmbeddedAnnounce(): void
	{
		$app = $this->app();
		self::assertNotNull($app->backfill);

		$report = $app->backfill->backfill(
			self::BOB,
			'https://remote.example/users/bob/outbox?type=Announce&activity=announce-media',
		);
		self::assertSame(1, $report->stored);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('boost', $posts[0]['kind']);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame('A historical test image', $posts[0]['attachments'][0]['alt_text']);
		self::assertSame(1, $this->attachments->count());
	}

	public function testBackfillPreservesExistingLinksWhenOneHistoricalImageDisappears(): void
	{
		$app = $this->app();
		self::assertNotNull($app->backfill);

		$first = $app->backfill->backfill(
			self::BOB,
			'https://remote.example/users/bob/outbox?media=two&activity=preserve',
		);
		self::assertSame(1, $first->stored);
		self::assertSame(2, $this->attachments->count());

		$second = $app->backfill->backfill(
			self::BOB,
			'https://remote.example/users/bob/outbox?media=two-missing&activity=preserve',
		);
		self::assertSame(1, $second->duplicates);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(2, $posts[0]['attachments']);
		self::assertSame(2, $this->attachments->count());
		self::assertContains('remote_media_http_error', $this->logger->reasons());
	}

	public function testBackfillKeepsPostsWhoseHistoricalMediaIsBlockedOrCorrupt(): void
	{
		$app = $this->app();
		self::assertNotNull($app->backfill);

		foreach (['ssrf', 'corrupt'] as $mode) {
			$report = $app->backfill->backfill(
				self::BOB,
				'https://remote.example/users/bob/outbox?media=' . $mode,
			);
			self::assertSame(1, $report->stored, $mode);
		}

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(2, $posts);
		foreach ($posts as $post) {
			self::assertArrayNotHasKey('attachments', $post);
			self::assertSame('historical post with a remote picture', $post['content']);
		}

		self::assertSame(0, $this->attachments->count());
		self::assertSame([], $this->blobs->list('media'));
		self::assertContains('remote_media_ssrf_blocked', $this->logger->reasons());
		self::assertContains('remote_media_invalid_image', $this->logger->reasons());
	}

	public function testBadRemoteMediaLeavesThePostAvailableWithoutAttachments(): void
	{
		$app = $this->app(new ArrayConfig([
			'social' => [
				'instance.url' => 'https://social.example',
				'media.remote_max_bytes' => '1000',
				'media.remote_timeout_seconds' => '1',
			],
		]));

		$cases = [
			'ssrf' => [self::$server->baseUrl . '/image.png', 'remote_media_ssrf_blocked'],
			'redirect-private' => [self::MEDIA_HOST . '/redirect-private', 'remote_media_ssrf_blocked'],
			'too-large' => [self::MEDIA_HOST . '/too-large', 'remote_media_too_large'],
			'corrupt' => [self::MEDIA_HOST . '/corrupt', 'remote_media_invalid_image'],
			'declared-mismatch' => [self::MEDIA_HOST . '/image.png', 'remote_media_invalid_image', 'image/jpeg'],
			'wrong-type' => [self::MEDIA_HOST . '/wrong-type', 'remote_media_invalid_image'],
			'missing' => [self::MEDIA_HOST . '/missing', 'remote_media_http_error'],
			'timeout' => [self::MEDIA_HOST . '/slow', 'remote_media_timeout'],
		];

		$expectedReasons = [];
		$index = 0;
		foreach ($cases as $name => $case) {
			$url = $case[0];
			$reason = $case[1];
			$declared = $case[2] ?? 'image/png';
			++$index;
			$response = $this->deliver($app, $this->create(
				'https://remote.example/activities/create-bad-' . $name,
				'https://remote.example/notes/bad-' . $name,
				'still available ' . $name,
				'2026-11-11T10:0' . $index . ':00Z',
				[[
					'type' => 'Image',
					'url' => $url,
					'mediaType' => $declared,
					'name' => 'bad image',
				]],
			));

			self::assertSame(202, $response->status, $name);
			$expectedReasons[] = $reason;
		}

		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(count($cases), $posts);
		foreach ($posts as $post) {
			self::assertArrayNotHasKey('attachments', $post);
			self::assertStringStartsWith('still available ', $post['content']);
		}

		self::assertSame(0, $this->attachments->count());
		self::assertSame([], $this->blobs->list('media'));
		foreach ($expectedReasons as $reason) {
			self::assertTrue(
				in_array($reason, $this->logger->reasons(), true),
				'Expected a ' . $reason . ' log entry, got: ' . implode(', ', $this->logger->reasons()),
			);
		}
	}

	public function testAFailedLinkRemovesNewlyCreatedRowsAndBlobs(): void
	{
		$app = $this->app(null, new FailingRemotePostLinkRepository(new InMemoryRemotePostRepository()));

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/create-link-failure',
			'https://remote.example/notes/link-failure',
			'post survives a link failure',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png',
				'mediaType' => 'image/png',
				'name' => 'cleaned up',
			]],
		));

		self::assertSame(202, $response->status);
		$app->worker->runOnce(10);
		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame('post survives a link failure', $posts[0]['content']);
		self::assertArrayNotHasKey('attachments', $posts[0]);
		self::assertSame(0, $this->attachments->count());
		self::assertSame([], $this->blobs->list('media'));
		self::assertContains('remote_media_link_failed', $this->logger->reasons());
	}

	public function testOnlyTenAttachmentsAreImportedPerPost(): void
	{
		$app = $this->app();
		$attachments = [];
		for ($index = 1; $index <= 11; ++$index) {
			$attachments[] = [
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?slot=' . $index,
				'mediaType' => 'image/png',
				'name' => 'slot ' . $index,
			];
		}

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/create-many',
			'https://remote.example/notes/many',
			'eleven images',
			'2026-11-11T10:01:00Z',
			$attachments,
		));

		self::assertSame(202, $response->status);
		$app->worker->runOnce(10);
		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(10, $posts[0]['attachments']);
		self::assertSame(10, $this->attachments->count());
		self::assertContains('remote_media_attachment_limit', $this->logger->reasons());
	}

	public function testTheInboxAcknowledgesBeforeRemoteMediaIsFetched(): void
	{
		$app = $this->app();

		$response = $this->deliver($app, $this->create(
			'https://remote.example/activities/create-deferred',
			'https://remote.example/notes/deferred',
			'a post whose picture arrives later',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png',
				'mediaType' => 'image/png',
				'name' => 'deferred image',
			]],
		));

		self::assertSame(202, $response->status);

		// The acknowledgement did not wait for the origin: no media request
		// left the process and the post is stored without attachments.
		self::assertSame([], $this->http->requests);
		self::assertSame(1, $app->queue->pendingCount());

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertArrayNotHasKey('attachments', $posts[0]);

		self::assertSame(1, $app->worker->runOnce(10));

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts[0]['attachments']);
		self::assertCount(1, $this->http->requests);

		// A repeated worker pass finds nothing left to do.
		self::assertSame(0, $app->worker->runOnce(10));
		self::assertCount(1, $this->http->requests);
	}

	public function testADeleteBeforeTheWorkerRunsSkipsTheMediaFetch(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-deleted',
			'https://remote.example/notes/deleted',
			'a post deleted before its picture arrived',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png',
				'mediaType' => 'image/png',
			]],
		))->status);

		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/delete-deleted',
			'type' => 'Delete',
			'actor' => self::BOB,
			'object' => 'https://remote.example/notes/deleted',
		])->status);

		self::assertSame(1, $app->worker->runOnce(10));

		// The queued job re-validated the post, saw the tombstone and never
		// touched the network.
		self::assertSame([], $this->http->requests);
		self::assertSame(0, $this->attachments->count());
		self::assertSame([], $this->blobs->list('media'));
		self::assertSame(0, $app->queue->pendingCount());
	}

	public function testCreateAndEditJobsQueuedTogetherImportEveryAdvertisedImage(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-two-step',
			'https://remote.example/notes/two-step',
			'a post that gains a second picture',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?first',
				'mediaType' => 'image/png',
				'name' => 'first picture',
			]],
		))->status);

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-two-step',
			'https://remote.example/notes/two-step',
			'a post that gains a second picture',
			'2026-11-11T10:05:00Z',
			[
				[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png?first',
					'mediaType' => 'image/png',
					'name' => 'first picture',
				],
				[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png?second',
					'mediaType' => 'image/png',
					'name' => 'second picture',
				],
			],
		))->status);

		self::assertSame(2, $app->queue->pendingCount());
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(2, $posts[0]['attachments']);
		self::assertSame(2, $this->attachments->count());
	}

	public function testATransientMediaFailureIsRetriedByTheQueue(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-retry',
			'https://remote.example/notes/retry',
			'a post whose picture is temporarily gone',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/missing',
				'mediaType' => 'image/png',
			]],
		))->status);

		// The fetch failure reschedules the job instead of completing it, so
		// a peer that restores the image is picked up by a later attempt.
		$app->worker->runOnce(10);
		self::assertSame(1, $app->queue->pendingCount());
		self::assertSame(0, $app->queue->deadLetterCount());
		self::assertContains('remote_media_http_error', $this->logger->reasons());

		$this->clock->advance(31);
		$app->worker->runOnce(10);
		self::assertSame(1, $app->queue->pendingCount());
		self::assertSame(0, $app->queue->deadLetterCount());
	}

	public function testAnUpdateThatRemovesAnAttachmentUnlinksItFromThePostAndItsBoosts(): void
	{
		$this->followCarol();
		$app = $this->app();

		$noteId = 'https://remote.example/notes/edit-removal';
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-removal',
			$noteId,
			'a post that loses a picture',
			'2026-11-11T10:01:00Z',
			[
				[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png?keep',
					'mediaType' => 'image/png',
					'name' => 'kept picture',
				],
				[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png?drop',
					'mediaType' => 'image/png',
					'name' => 'dropped picture',
				],
			],
		))->status);

		$app->worker->runOnce(10);
		self::assertSame(2, $this->attachments->count());

		// Carol boosts the note with a bare object id, the way peers that do
		// not embed the object announce it.
		self::assertSame(202, $this->deliverCarol($app, [
			'id' => 'https://remote.example/activities/announce-removal',
			'type' => 'Announce',
			'actor' => self::CAROL,
			'published' => '2026-11-11T10:02:00Z',
			'object' => $noteId,
		])->status);
		$app->worker->runOnce(10);

		// The home timeline collapses a boost whose original is on the same
		// page, so the mirrored links are asserted on the stored rows: the
		// boost's link set must equal the original's, like its content
		// snapshot.
		$post = $this->remotePosts->findPostByObjectId($noteId);
		$boost = $this->remotePosts->findByActivityId('https://remote.example/activities/announce-removal');
		self::assertNotNull($post);
		self::assertNotNull($boost);
		self::assertCount(2, $this->attachmentIds($post->activityId));
		self::assertSame(
			$this->attachmentIds($post->activityId),
			$this->attachmentIds($boost->activityId),
		);

		// The edit drops the second image. Reconciliation runs inside the
		// Update's transaction, so the links are gone before the inbox
		// acknowledges — no worker pass is needed to see them.
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-removal',
			$noteId,
			'a post that lost a picture',
			'2026-11-11T10:05:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?keep',
				'mediaType' => 'image/png',
				'name' => 'kept picture',
			],
			],
		))->status);

		self::assertCount(1, $this->attachmentIds($post->activityId));
		self::assertSame(
			$this->attachmentIds($post->activityId),
			$this->attachmentIds($boost->activityId),
		);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame('kept picture', $posts[0]['attachments'][0]['alt_text']);

		// The queued import for the edit converges on the same set and the
		// dropped blob is discarded once nothing references it.
		$app->worker->runOnce(10);

		self::assertCount(1, $this->attachmentIds($post->activityId));
		self::assertSame(
			$this->attachmentIds($post->activityId),
			$this->attachmentIds($boost->activityId),
		);
		self::assertSame(1, $this->attachments->count());
	}

	public function testAnUpdateThatChangesAltTextUpdatesTheStoredAttachment(): void
	{
		$app = $this->app();

		$noteId = 'https://remote.example/notes/alt-edit';
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-alt',
			$noteId,
			'a post whose picture gets a new description',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?alt',
				'mediaType' => 'image/png',
				'name' => 'before the edit',
			]],
		))->status);
		$app->worker->runOnce(10);

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-alt',
			$noteId,
			'a post whose picture gets a new description',
			'2026-11-11T10:05:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?alt',
				'mediaType' => 'image/png',
				'name' => 'after the edit',
			]],
		))->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame('after the edit', $posts[0]['attachments'][0]['alt_text']);

		$stored = $this->attachments->find($posts[0]['attachments'][0]['id']);
		self::assertNotNull($stored);
		// The attachment keeps the description it was imported with; the
		// revision's new wording lives on this post's own link row, so a
		// second post sharing the image could carry a different one.
		self::assertSame('before the edit', $stored->altText);
		self::assertSame(1, $this->attachments->count());
	}

	public function testTwoPostsSharingARemoteUrlKeepTheirOwnAltText(): void
	{
		$app = $this->app();

		foreach (['first', 'second'] as $suffix) {
			self::assertSame(202, $this->deliver($app, $this->create(
				'https://remote.example/activities/create-shared-alt-' . $suffix,
				'https://remote.example/notes/shared-alt-' . $suffix,
				'post ' . $suffix,
				$suffix === 'first' ? '2026-11-11T10:01:00Z' : '2026-11-11T10:02:00Z',
				[[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png?shared-alt',
					'mediaType' => 'image/png',
					'name' => 'alt for ' . $suffix,
				]],
			))->status);
		}
		$app->worker->runOnce(10);

		// The bytes deduplicate to one attachment, but each post's link row
		// keeps the description its own revision advertised.
		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(2, $posts);
		$alts = [];
		foreach ($posts as $post) {
			self::assertCount(1, $post['attachments']);
			$alts[$post['content']] = $post['attachments'][0]['alt_text'];
		}
		self::assertSame('alt for first', $alts['post first']);
		self::assertSame('alt for second', $alts['post second']);
		self::assertSame($posts[0]['attachments'][0]['id'], $posts[1]['attachments'][0]['id']);
		self::assertSame(1, $this->attachments->count());
	}

	public function testARemoteVideoIsImportedAndServedWithRangeRequests(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-video',
			'https://remote.example/notes/video',
			'with a remote clip',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Video',
				'url' => self::MEDIA_HOST . '/video.mp4',
				'mediaType' => 'video/mp4',
				'name' => 'a remote clip',
			]],
		))->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		$shape = $posts[0]['attachments'][0];
		self::assertSame('video', $shape['media_type']);
		self::assertSame('video/mp4', $shape['mime_type']);
		self::assertSame('a remote clip', $shape['alt_text']);
		self::assertSame(1, $this->attachments->count());

		$stored = $this->attachments->find($shape['id']);
		self::assertNotNull($stored);
		$size = $stored->byteSize;

		$full = $app->handle(new Request('GET', '/api/v1/media/' . $shape['id']));
		self::assertSame(200, $full->status);
		self::assertSame('video/mp4', $full->header('Content-Type'));
		self::assertSame('bytes', $full->header('Accept-Ranges'));
		self::assertSame($size, strlen($full->body));

		// A player seeking into the clip gets a single satisfiable range.
		$partial = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $shape['id'],
			headers: ['Range' => 'bytes=0-3'],
		));
		self::assertSame(206, $partial->status);
		self::assertSame(substr($full->body, 0, 4), $partial->body);
		self::assertSame('bytes 0-3/' . $size, $partial->header('Content-Range'));

		$unsatisfiable = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $shape['id'],
			headers: ['Range' => 'bytes=' . ($size + 10) . '-'],
		));
		self::assertSame(416, $unsatisfiable->status);
		self::assertSame('bytes */' . $size, $unsatisfiable->header('Content-Range'));
	}

	public function testARemoteAudioTrackIsImportedThroughTheSamePipeline(): void
	{
		$app = $this->app();

		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-audio',
			'https://remote.example/notes/audio',
			'with a remote episode',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Audio',
				'url' => self::MEDIA_HOST . '/audio.mp3',
				'mediaType' => 'audio/mpeg',
				'name' => 'a remote episode',
			]],
		))->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		$shape = $posts[0]['attachments'][0];
		self::assertSame('audio', $shape['media_type']);
		self::assertSame('audio/mpeg', $shape['mime_type']);
		self::assertSame('a remote episode', $shape['alt_text']);
		self::assertSame(1, $this->attachments->count());

		$stored = $this->attachments->find($shape['id']);
		self::assertNotNull($stored);

		$partial = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/media/' . $shape['id'],
			headers: ['Range' => 'bytes=0-3'],
		));
		self::assertSame(206, $partial->status);
		self::assertSame('bytes 0-3/' . $stored->byteSize, $partial->header('Content-Range'));
	}

	public function testADocumentWhoseBytesDoNotMatchTheDeclaredTypeIsSkipped(): void
	{
		$app = $this->app();

		// A Document may advertise any media type; the stored copy still has
		// to probe as what it claims, so PNG bytes under video/mp4 are refused.
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-disguised',
			'https://remote.example/notes/disguised',
			'with a mislabeled file',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Document',
				'url' => self::MEDIA_HOST . '/disguised.mp4',
				'mediaType' => 'video/mp4',
				'name' => 'not really a video',
			]],
		))->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame([], $posts[0]['attachments'] ?? []);
		self::assertSame(0, $this->attachments->count());
		self::assertContains('remote_media_invalid_image', $this->logger->reasons());
	}

	public function testAnUpdateThatReplacesTheRemoteBytesRefreshesTheStoredCopy(): void
	{
		$app = $this->app();

		$noteId = 'https://remote.example/notes/mutable-media';
		$attachment = [
			'type' => 'Image',
			'url' => self::MEDIA_HOST . '/mutable.png',
			'mediaType' => 'image/png',
			'name' => 'before the refresh',
		];
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-mutable',
			$noteId,
			'a post whose picture changes underneath it',
			'2026-11-11T10:01:00Z',
			[$attachment],
		))->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		$attachmentId = $posts[0]['attachments'][0]['id'];
		$stored = $this->attachments->find($attachmentId);
		self::assertNotNull($stored);
		self::assertSame(120, $stored->width);
		self::assertSame(80, $stored->height);

		// The peer swaps the bytes behind the unchanged URL. The test server
		// derives its validators from the file, so the stored ETag no longer
		// matches and the conditional fetch answers with the new body.
		$replacement = $this->png(40, 30, 200, 30, 30);
		self::assertNotFalse(file_put_contents(self::$server->mutablePath(), $replacement));

		$attachment['name'] = 'after the refresh';
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-mutable',
			$noteId,
			'a post whose picture changes underneath it',
			'2026-11-11T10:05:00Z',
			[$attachment],
		))->status);
		$app->worker->runOnce(10);

		// The same attachment id keeps every link and alt text; only the
		// stored bytes and their derived media were replaced.
		self::assertSame(1, $this->attachments->count());
		$refreshed = $this->attachments->find($attachmentId);
		self::assertNotNull($refreshed);
		self::assertSame($attachmentId, $refreshed->id);
		self::assertSame(strlen($replacement), $refreshed->byteSize);
		self::assertSame(40, $refreshed->width);
		self::assertSame(30, $refreshed->height);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertSame('after the refresh', $posts[0]['attachments'][0]['alt_text']);

		// A further revision over unchanged bytes is answered 304 by the
		// stored validators and leaves the copy exactly as it is.
		$attachment['name'] = 'still the same picture';
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-mutable-again',
			$noteId,
			'a post whose picture changes underneath it',
			'2026-11-11T10:06:00Z',
			[$attachment],
		))->status);
		$app->worker->runOnce(10);

		self::assertSame(1, $this->attachments->count());
		$stable = $this->attachments->find($attachmentId);
		self::assertNotNull($stable);
		self::assertSame(strlen($replacement), $stable->byteSize);
		self::assertSame(40, $stable->width);
		self::assertSame(30, $stable->height);
	}

	public function testARemovedAttachmentSharedWithAnotherPostSurvives(): void
	{
		$app = $this->app();

		foreach (['shared-a', 'shared-b'] as $suffix) {
			self::assertSame(202, $this->deliver($app, $this->create(
				'https://remote.example/activities/create-' . $suffix,
				'https://remote.example/notes/' . $suffix,
				'post ' . $suffix,
				'2026-11-11T10:01:00Z',
				[[
					'type' => 'Image',
					'url' => self::MEDIA_HOST . '/image.png',
					'mediaType' => 'image/png',
					'name' => 'shared picture',
				]],
			))->status);
		}
		$app->worker->runOnce(10);
		self::assertSame(1, $this->attachments->count());

		// An explicit empty list clears every attachment; the helper cannot
		// express it because an absent field means "unchanged".
		$update = $this->update(
			'https://remote.example/activities/update-shared-a',
			'https://remote.example/notes/shared-a',
			'post shared-a, edited',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['attachments'] = [];
		self::assertSame(202, $this->deliver($app, $update)->status);
		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(2, $posts);
		$byContent = [];
		foreach ($posts as $post) {
			$byContent[$post['content']] = $post;
		}
		self::assertSame([], $byContent['post shared-a, edited']['attachments'] ?? []);
		self::assertCount(1, $byContent['post shared-b']['attachments']);

		// The blob survives: the second post still references it.
		self::assertSame(1, $this->attachments->count());
	}

	public function testAQueuedImportFromAnOlderRevisionCannotResurrectRemovedMedia(): void
	{
		$app = $this->app();

		$noteId = 'https://remote.example/notes/stale-job';
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-stale-job',
			$noteId,
			'a post edited before its picture arrived',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?stale',
				'mediaType' => 'image/png',
				'name' => 'removed before import',
			]],
		))->status);

		// The edit lands while the Create's import job is still queued; it
		// advertises no attachments at all.
		$update = $this->update(
			'https://remote.example/activities/update-stale-job',
			$noteId,
			'a post edited before its picture arrived',
			'2026-11-11T10:05:00Z',
		);
		$update['object']['attachments'] = [];
		self::assertSame(202, $this->deliver($app, $update)->status);

		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertSame([], $posts[0]['attachments'] ?? []);
		self::assertSame(0, $this->attachments->count());
		self::assertSame([], $this->blobs->list('media'));
	}

	public function testAnOlderRevisionDeliveredLateDoesNotReplaceNewerMedia(): void
	{
		$app = $this->app();

		$noteId = 'https://remote.example/notes/out-of-order';
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-out-of-order',
			$noteId,
			'a post edited twice',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?first',
				'mediaType' => 'image/png',
				'name' => 'first picture',
			]],
		))->status);

		// The newer edit swaps the picture; the older edit arrives late and
		// must be refused before it can touch links or queue a stale import.
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-newer',
			$noteId,
			'a post edited twice',
			'2026-11-11T10:05:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?second',
				'mediaType' => 'image/png',
				'name' => 'second picture',
			]],
		))->status);

		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-older',
			$noteId,
			'a post edited twice',
			'2026-11-11T10:03:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?first',
				'mediaType' => 'image/png',
				'name' => 'first picture',
			]],
		))->status);

		$app->worker->runOnce(10);

		$posts = $this->feed($app)->decodedBody()['posts'];
		self::assertCount(1, $posts);
		self::assertCount(1, $posts[0]['attachments']);
		self::assertSame('second picture', $posts[0]['attachments'][0]['alt_text']);
		self::assertSame(1, $this->attachments->count());
	}

	public function testADeletedPostKeepsItsStoredMedia(): void
	{
		$app = $this->app();

		$noteId = 'https://remote.example/notes/deleted-media';
		self::assertSame(202, $this->deliver($app, $this->create(
			'https://remote.example/activities/create-deleted-media',
			$noteId,
			'a post deleted with its picture',
			'2026-11-11T10:01:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?deleted',
				'mediaType' => 'image/png',
				'name' => 'deleted picture',
			]],
		))->status);
		$app->worker->runOnce(10);
		self::assertSame(1, $this->attachments->count());

		self::assertSame(202, $this->deliver($app, [
			'id' => 'https://remote.example/activities/delete-media',
			'type' => 'Delete',
			'actor' => self::BOB,
			'object' => $noteId,
		])->status);

		// A late edit for the tombstoned object changes nothing and the
		// already-imported blob is not orphaned.
		self::assertSame(202, $this->deliver($app, $this->update(
			'https://remote.example/activities/update-deleted-media',
			$noteId,
			'a post deleted with its picture',
			'2026-11-11T10:05:00Z',
			[[
				'type' => 'Image',
				'url' => self::MEDIA_HOST . '/image.png?other',
				'mediaType' => 'image/png',
			]],
		))->status);
		$app->worker->runOnce(10);

		self::assertSame([], $this->feed($app)->decodedBody()['posts']);
		self::assertSame(1, $this->attachments->count());
	}

	private function followCarol(): void
	{
		$this->following->insert(new FollowedActor(
			'f2',
			'alice',
			self::CAROL,
			self::CAROL_INBOX,
			Time::parse('2026-11-11T09:00:00Z'),
		));
	}

	/**
	 * The attachment ids linked to one remote activity, in link order.
	 *
	 * @return list<string>
	 */
	private function attachmentIds(string $activityId): array
	{
		return $this->remotePosts->attachmentIdsFor([$activityId])[$activityId] ?? [];
	}

	private function app(
		?ArrayConfig $config = null,
		?RemotePostRepository $remotePosts = null,
	): Application {
		$config ??= new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]);

		return Application::inMemory(
			clock: $this->clock,
			config: $config,
			httpClient: $this->http,
			signingKey: self::$localKey,
			actorResolver: new InMemoryActorResolver([
				self::BOB_KEY => new RemoteActor(
					self::BOB,
					self::BOB_KEY,
					self::BOB_INBOX,
					self::$remoteKey->publicKeyPem(),
				),
				self::CAROL_KEY => new RemoteActor(
					self::CAROL,
					self::CAROL_KEY,
					self::CAROL_INBOX,
					self::$carolKey->publicKeyPem(),
				),
			]),
			activityLog: new InMemoryActivityLog(),
			followingRepository: $this->following,
			remotePostRepository: $remotePosts ?? $this->remotePosts,
			attachmentRepository: $this->attachments,
			blobStore: $this->blobs,
			hostResolver: new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'media.remote.example' => ['93.184.216.34'],
			]),
			logger: $this->logger,
		);
	}

	private function feed(Application $app): Response
	{
		return $app->handle(new Request('GET', '/api/v1/timelines/home', userId: 'alice'));
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliver(Application $app, array $activity): Response
	{
		return $this->deliverAs($app, $activity, self::$remoteKey, self::BOB_KEY);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliverCarol(Application $app, array $activity): Response
	{
		return $this->deliverAs($app, $activity, self::$carolKey, self::CAROL_KEY);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliverAs(Application $app, array $activity, RsaKeyPair $key, string $keyId): Response
	{
		$body = json_encode($activity, JSON_THROW_ON_ERROR);
		$headers = HttpSignature::sign(
			$key,
			$keyId,
			'POST',
			'/inbox',
			'localhost',
			$body,
			$this->clock->now(),
		);

		return $app->handle(new Request(
			method: 'POST',
			path: '/inbox',
			headers: $headers,
			body: $body,
		));
	}

	/**
	 * @param list<array<string, mixed>> $attachments
	 *
	 * @return array<string, mixed>
	 */
	private function create(
		string $activityId,
		string $noteId,
		string $content,
		string $publishedAt,
		array $attachments = [],
	): array {
		$object = [
			'id' => $noteId,
			'type' => 'Note',
			'attributedTo' => self::BOB,
			'content' => $content,
			'published' => $publishedAt,
		];
		if ($attachments !== []) {
			$object['attachments'] = $attachments;
		}

		return [
			'id' => $activityId,
			'type' => 'Create',
			'actor' => self::BOB,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'published' => $publishedAt,
			'object' => $object,
		];
	}

	private function update(
		string $activityId,
		string $noteId,
		string $content,
		string $updatedAt,
		array $attachments = [],
	): array {
		$object = [
			'id' => $noteId,
			'type' => 'Note',
			'attributedTo' => self::BOB,
			'content' => $content,
			'published' => '2026-11-11T10:01:00Z',
			'updated' => $updatedAt,
		];
		if ($attachments !== []) {
			$object['attachments'] = $attachments;
		}

		return [
			'id' => $activityId,
			'type' => 'Update',
			'actor' => self::BOB,
			'published' => $updatedAt,
			'object' => $object,
		];
	}

	/**
	 * A real PNG of the given size and colour, for rewriting the mutable
	 * fixture between revisions.
	 */
	private function png(int $width, int $height, int $red, int $green, int $blue): string
	{
		$image = imagecreatetruecolor($width, $height);
		if ($image === false) {
			self::fail('GD is required for the remote-media test.');
		}
		$color = imagecolorallocate($image, $red, $green, $blue);
		imagefill($image, 0, 0, $color);
		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();
		imagedestroy($image);

		if (!is_string($bytes)) {
			self::fail('Could not encode the test PNG.');
		}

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
