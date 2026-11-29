<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\LinkCard;

use AlohaSocial\Core\Domain\LinkCard\InMemoryLinkCardRepository;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Service\Federation\LinkPreviewFetcher;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Core\Service\Federation\RemoteMediaFetcher;
use AlohaSocial\Core\Service\LinkCard\LinkPreviewJobHandler;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use GdImage;
use PHPUnit\Framework\TestCase;

use function imagecreatetruecolor;
use function imagepng;
use function ob_get_clean;
use function ob_start;

final class LinkPreviewJobHandlerTest extends TestCase
{
	private const PAGE_URL = 'https://example.com/a';

	private InMemoryPostRepository $posts;

	private InMemoryLinkCardRepository $cards;

	private FakeHttpClient $http;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->posts = new InMemoryPostRepository();
		$this->cards = new InMemoryLinkCardRepository();
		$this->http = new FakeHttpClient();
		$this->clock = new FrozenClock(Time::parse('2026-11-29T12:00:00Z'));
	}

	public function testAMatchingJobStoresTheParsedCard(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL);
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'text/html'],
			'<html><head><meta property="og:title" content="A title">'
				. '<meta property="og:description" content="A description"></head></html>',
		));

		$this->handler()->handle($this->job('p1', 1, self::PAGE_URL));

		$card = $this->cards->forPosts(['p1'])['p1'] ?? null;
		self::assertNotNull($card);
		self::assertSame(self::PAGE_URL, $card->url);
		self::assertSame('A title', $card->title);
		self::assertSame('A description', $card->description);
		self::assertNull($card->imageAttachmentId);
		self::assertEquals(Time::parse('2026-11-29T12:00:00Z'), $card->fetchedAt);
		self::assertCount(1, $this->http->requests);
		self::assertSame(self::PAGE_URL, $this->http->requests[0]['url']);
	}

	public function testThePreviewImageIsImportedThroughTheMediaService(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL);
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'text/html'],
			'<meta property="og:title" content="T">'
				. '<meta property="og:image" content="https://img.example/cover.png">',
		));
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'image/png'],
			$this->pngBytes(),
		));

		$this->handler(withMedia: true)->handle($this->job('p1', 1, self::PAGE_URL));

		$card = $this->cards->forPosts(['p1'])['p1'] ?? null;
		self::assertNotNull($card);
		self::assertNotNull($card->imageAttachmentId);
		self::assertCount(2, $this->http->requests);
		self::assertSame('https://img.example/cover.png', $this->http->requests[1]['url']);
	}

	public function testAnUnimportableImageStillLeavesTheTextCard(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL);
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'text/html'],
			'<meta property="og:title" content="T">'
				. '<meta property="og:image" content="https://img.example/cover.png">',
		));
		// The image host refuses: the card must survive without an image.
		$this->http->queueResponse(new HttpResponse(404));

		$this->handler(withMedia: true)->handle($this->job('p1', 1, self::PAGE_URL));

		$card = $this->cards->forPosts(['p1'])['p1'] ?? null;
		self::assertNotNull($card);
		self::assertSame('T', $card->title);
		self::assertNull($card->imageAttachmentId);
	}

	public function testStaleRestrictedAndDeletedPostsAreNeverFetched(): void
	{
		// Wrong revision.
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL, revision: 2);
		// Now followers-only.
		$this->insertPost('p2', Visibility::Followers, 'read ' . self::PAGE_URL);
		// Direct.
		$this->insertPost('p3', Visibility::Direct, 'read ' . self::PAGE_URL, recipients: ['reader-1']);
		// Deleted.
		$this->insertPost('p4', Visibility::Public, 'read ' . self::PAGE_URL, deleted: true);
		// The URL is no longer the first link.
		$this->insertPost('p5', Visibility::Public, 'read https://other.example/x and ' . self::PAGE_URL);

		foreach (['p1', 'p2', 'p3', 'p4', 'p5'] as $postId) {
			$this->handler()->handle($this->job($postId, 1, self::PAGE_URL));
		}

		self::assertSame([], $this->http->requests);
		self::assertSame([], $this->cards->forPosts(['p1', 'p2', 'p3', 'p4', 'p5']));
	}

	public function testAPrivatelyRoutedUrlIsRefusedWithoutACard(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read http://127.0.0.1/internal');

		$this->handler()->handle($this->job('p1', 1, 'http://127.0.0.1/internal'));

		self::assertSame([], $this->cards->forPosts(['p1']));
		self::assertSame([], $this->http->requests);
	}

	public function testRetryableTransportFailuresAreRethrownForTheQueue(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL);
		$this->http->queueTransportFailure(new HttpClientException('Operation timed out'));

		try {
			$this->handler()->handle($this->job('p1', 1, self::PAGE_URL));
			self::fail('A transient failure should be retried by the queue.');
		} catch (RemoteFetchException $exception) {
			self::assertSame('link_preview_timeout', $exception->reason);
		}

		self::assertSame([], $this->cards->forPosts(['p1']));
	}

	public function testAPageWithoutMetadataCompletesWithoutACard(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL);
		$this->http->queueResponse(new HttpResponse(200, ['content-type' => 'text/html'], '<html><body>nothing</body></html>'));

		$this->handler()->handle($this->job('p1', 1, self::PAGE_URL));

		self::assertSame([], $this->cards->forPosts(['p1']));
	}

	public function testADisabledFetcherOrBadPayloadStopsTheJob(): void
	{
		$this->insertPost('p1', Visibility::Public, 'read ' . self::PAGE_URL);

		$this->handler(config: ['link_preview.enabled' => 'false'])
			->handle($this->job('p1', 1, self::PAGE_URL));

		self::assertSame([], $this->http->requests);

		$this->expectException(InvalidJobPayloadException::class);
		$this->handler()->handle(new Job('j2', JobType::LINK_PREVIEW, ['post_id' => 'p1'], $this->clock->now()));
	}

	public function testAMissingPostIsSkipped(): void
	{
		$this->handler()->handle($this->job('ghost', 1, self::PAGE_URL));

		self::assertSame([], $this->http->requests);
	}

	private function handler(bool $withMedia = false, array $config = []): LinkPreviewJobHandler
	{
		$configuration = new ArrayConfig(['social' => $config]);
		$fetcher = new LinkPreviewFetcher(
			$this->http,
			new TestHostResolver([
				'example.com' => ['93.184.216.34'],
				'img.example' => ['93.184.216.35'],
				'other.example' => ['93.184.216.36'],
			]),
			$configuration,
		);
		$mediaFetcher = new RemoteMediaFetcher(
			$this->http,
			new TestHostResolver([
				'example.com' => ['93.184.216.34'],
				'img.example' => ['93.184.216.35'],
				'other.example' => ['93.184.216.36'],
			]),
			$configuration,
		);

		$media = null;
		if ($withMedia) {
			$media = new MediaService(
				attachments: new InMemoryAttachmentRepository(),
				posts: $this->posts,
				blobs: new InMemoryBlobStore(),
				images: new \AlohaSocial\Core\Platform\Image\GdImageProcessor(),
				config: $configuration,
				clock: $this->clock,
				ids: new RandomIdGenerator(),
			);
		}

		return new LinkPreviewJobHandler(
			$this->posts,
			$this->cards,
			$fetcher,
			$this->clock,
			mediaFetcher: $mediaFetcher,
			media: $media,
		);
	}

	private function job(string $postId, int $revision, string $url): Job
	{
		return new Job(
			'job-1',
			JobType::LINK_PREVIEW,
			['post_id' => $postId, 'revision' => $revision, 'url' => $url],
			$this->clock->now(),
		);
	}

	private function insertPost(
		string $id,
		Visibility $visibility,
		string $content,
		int $revision = 1,
		array $recipients = [],
		bool $deleted = false,
	): void {
		$this->posts->insert(new Post(
			id: $id,
			authorId: 'author-1',
			content: $content,
			visibility: $visibility,
			publishedAt: Time::parse('2026-11-29T10:00:00Z'),
			recipientIds: $recipients,
			revision: $revision,
			deletedAt: $deleted ? Time::parse('2026-11-29T11:00:00Z') : null,
		));
	}

	private function pngBytes(): string
	{
		$image = imagecreatetruecolor(1, 1);
		self::assertInstanceOf(GdImage::class, $image);

		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();
		self::assertIsString($bytes);

		return $bytes;
	}
}
