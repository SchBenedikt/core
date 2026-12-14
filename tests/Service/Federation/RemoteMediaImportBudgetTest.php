<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteAttachment;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\Federation\RemoteMediaException;
use AlohaSocial\Core\Service\Federation\RemoteMediaFetcher;
use AlohaSocial\Core\Service\Federation\RemoteMediaService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\MutableMonotonicClock;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefill;
use function imagepng;
use function ob_get_clean;
use function ob_start;

/**
 * One post's media import has a total budget: ten slow attachments must
 * not occupy a worker for ten full fetch timeouts. Candidates fetched
 * inside the budget link normally; once it is exhausted the rest are
 * skipped with remote_media_timeout and never reach the network.
 */
final class RemoteMediaImportBudgetTest extends TestCase
{
	private FakeHttpClient $http;

	private MutableMonotonicClock $monotonic;

	private InMemoryRemotePostRepository $remotePosts;

	private InMemoryAttachmentRepository $attachments;

	private RemoteMediaService $service;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->monotonic = new MutableMonotonicClock();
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
			new TestHostResolver(['media.example' => ['93.184.216.34']]),
			$config,
			$this->monotonic,
		);

		$this->service = new RemoteMediaService(
			$fetcher,
			$media,
			$this->remotePosts,
			new NullLogger(),
			new InMemoryJobQueue($clock, new RandomIdGenerator()),
			null,
			$this->monotonic,
		);
	}

	public function testThePerPostBudgetCapsEachFetchAndSkipsTheRest(): void
	{
		$post = $this->post('act-budget');
		$this->remotePosts->insert($post);

		// Each response costs 25s of monotonic time: the first fetch gets
		// the configured 10s, the second only the 5s left in the 30s budget,
		// and the third is never attempted.
		$this->queueSlowPng(25.0);
		$this->queueSlowPng(25.0);
		$this->queueSlowPng(25.0);

		$candidates = [
			$this->candidate('https://media.example/one.png'),
			$this->candidate('https://media.example/two.png'),
			$this->candidate('https://media.example/three.png'),
		];

		try {
			$this->service->importCandidates($post, $candidates);
			self::fail('Budget exhaustion must surface as a retryable failure after partial linking.');
		} catch (RemoteMediaException $exception) {
			self::assertSame('remote_media_timeout', $exception->reason);
		}

		self::assertCount(2, $this->http->requests);
		self::assertSame(10, $this->http->requests[0]['timeout']);
		self::assertSame(5, $this->http->requests[1]['timeout']);

		self::assertNotNull($this->attachments->findBySourceUrl('https://media.example/one.png'));
		self::assertNotNull($this->attachments->findBySourceUrl('https://media.example/two.png'));
		self::assertNull($this->attachments->findBySourceUrl('https://media.example/three.png'));
		self::assertCount(2, $this->remotePosts->attachmentIdsFor([$post->activityId])[$post->activityId] ?? []);

		// The queue retry gets a fresh budget: the two linked candidates
		// reuse their local copies by source URL (no fetch), the third now
		// imports, and the pass completes.
		$this->queueSlowPng(1.0);
		$this->service->importCandidates($post, $candidates);

		self::assertCount(3, $this->http->requests);
		self::assertNotNull($this->attachments->findBySourceUrl('https://media.example/three.png'));
		self::assertCount(3, $this->remotePosts->attachmentIdsFor([$post->activityId])[$post->activityId] ?? []);
	}

	public function testAFastImportIsUnaffectedByTheBudget(): void
	{
		$post = $this->post('act-fast');
		$this->remotePosts->insert($post);
		$this->queueSlowPng(1.0);
		$this->queueSlowPng(1.0);

		$this->service->importCandidates($post, [
			$this->candidate('https://media.example/one.png'),
			$this->candidate('https://media.example/two.png'),
		]);

		self::assertCount(2, $this->http->requests);
		self::assertSame(10, $this->http->requests[0]['timeout']);
		self::assertSame(10, $this->http->requests[1]['timeout']);
		self::assertCount(2, $this->remotePosts->attachmentIdsFor([$post->activityId])[$post->activityId] ?? []);
	}

	private function queueSlowPng(float $advanceSeconds): void
	{
		$png = $this->png();
		$clock = $this->monotonic;
		$this->http->queueResponseFactory(
			static function () use ($png, $clock, $advanceSeconds): HttpResponse {
				$clock->advance($advanceSeconds);

				return new HttpResponse(200, ['content-type' => 'image/png'], $png);
			},
		);
	}

	private function candidate(string $url): RemoteAttachment
	{
		return new RemoteAttachment(
			url: $url,
			declaredMimeType: 'image/png',
			kind: MediaKind::Image,
		);
	}

	private function post(string $activityId): RemotePost
	{
		return new RemotePost(
			activityId: $activityId,
			objectId: 'https://remote.example/objects/' . $activityId,
			actorId: 'https://remote.example/actors/alice',
			kind: RemotePostKind::Post,
			content: 'with pictures',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-29T10:00:00Z'),
		);
	}

	private function png(): string
	{
		$image = imagecreatetruecolor(8, 8);
		self::assertNotFalse($image);
		imagefill($image, 0, 0, imagecolorallocate($image, 10, 200, 90));

		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();

		self::assertIsString($bytes);

		return $bytes;
	}
}
