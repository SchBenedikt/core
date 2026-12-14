<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillState;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\TerminalJobException;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Service\Federation\RemoteBackfillException;
use AlohaSocial\Core\Service\Federation\RemoteBackfillScheduler;
use AlohaSocial\Core\Service\Federation\RemoteOutboxBackfill;
use AlohaSocial\Core\Service\Federation\RemoteOutboxBackfillJobHandler;
use AlohaSocial\Core\Service\Federation\RemotePostFactory;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The queued backfill must survive restarts: every batch re-reads the
 * durable checkpoint, resumes at its page/item cursor and only requeues
 * itself while pages remain.
 */
final class RemoteOutboxBackfillJobTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const OUTBOX = 'https://remote.example/users/bob/outbox';

	private FakeHttpClient $http;

	private InMemoryRemotePostRepository $posts;

	private InMemoryFollowingRepository $following;

	private InMemoryRemoteBackfillCheckpointStore $checkpoints;

	private InMemoryJobQueue $queue;

	private FrozenClock $clock;

	private RemoteBackfillScheduler $scheduler;

	private RemoteOutboxBackfillJobHandler $handler;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->posts = new InMemoryRemotePostRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->following->insert(new FollowedActor(
			'f1',
			'alice',
			self::ACTOR,
			'https://remote.example/users/bob/inbox',
			Time::parse('2026-11-11T09:00:00Z'),
		));

		$this->checkpoints = new InMemoryRemoteBackfillCheckpointStore();
		$this->clock = new FrozenClock(Time::parse('2026-11-11T12:00:00Z'));
		$this->queue = new InMemoryJobQueue($this->clock, new SequenceIdGenerator('job-'));

		$backfill = new RemoteOutboxBackfill(
			$this->http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'other.example' => ['93.184.216.35'],
			]),
			$this->posts,
			new RemotePostFactory($this->clock),
			$this->following,
		);

		$this->scheduler = new RemoteBackfillScheduler(
			$backfill,
			$this->checkpoints,
			$this->queue,
			$this->clock,
		);
		$this->handler = new RemoteOutboxBackfillJobHandler($this->scheduler);
	}

	public function testBatchesResumeFromTheCheckpointUntilTheOutboxEnds(): void
	{
		// Request order: root, page 1 (batch 1), page 1 again + page 2 (batch 2).
		$this->queuePage([
			'type' => 'OrderedCollection',
			'first' => self::OUTBOX . '?page=1',
		]);
		$this->queuePage($this->pageOne());
		$this->queuePage($this->pageOne());
		$this->queuePage([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-4', 'https://remote.example/notes/4', 'four'),
			],
		]);

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX, maxItems: 2, maxPages: 10);

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertNotNull($checkpoint);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertNull($checkpoint->cursor);
		self::assertSame(1, $this->queue->pendingCount());

		// First batch: two items of page one, then a continuation job.
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertSame(self::OUTBOX . '?page=1', $checkpoint->cursor?->pageUrl);
		self::assertSame(2, $checkpoint->cursor?->itemOffset);
		self::assertSame(2, $checkpoint->stored);
		self::assertSame(1, $this->queue->pendingCount());

		// Second batch resumes at the offset: page one's items are not
		// stored twice, and the walk continues onto page two.
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Completed, $checkpoint->state);
		self::assertSame(4, $checkpoint->stored);
		self::assertSame(0, $this->queue->pendingCount());
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-4'));

		self::assertSame([
			self::OUTBOX,
			self::OUTBOX . '?page=1',
			self::OUTBOX . '?page=1',
			self::OUTBOX . '?page=2',
		], array_map(
			static fn (array $request): string => $request['url'],
			$this->http->requests,
		));
	}

	public function testAReplayedJobDoesNotStoreActivitiesTwice(): void
	{
		// The outbox root is fetched once per batch.
		$this->queuePage($this->rootPage());
		$this->queuePage($this->rootPage());

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX, maxItems: 1);
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertSame(1, $checkpoint->stored);

		// A redelivered job resumes at the stored offset instead of
		// restarting the page, so nothing is stored or counted twice.
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Completed, $checkpoint->state);
		self::assertSame(2, $checkpoint->stored);
		self::assertSame(0, $checkpoint->duplicates);
	}

	public function testARunOnAFinishedCheckpointFetchesNothing(): void
	{
		$this->queuePage($this->rootPage());

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX);
		$this->workAll();
		self::assertSame(RemoteBackfillState::Completed, $this->checkpoints->find(self::ACTOR)?->state);

		$requestCount = count($this->http->requests);
		$this->scheduler->run(self::ACTOR);
		$this->handler->handle($this->job());

		self::assertCount($requestCount, $this->http->requests);
		self::assertSame(2, $this->checkpoints->find(self::ACTOR)?->stored);
	}

	public function testThePageBudgetStopsBeforeTheNextFetch(): void
	{
		// An empty first page still costs a fetch; with maxPages=2 the root
		// plus first page fill the budget, so page two waits for the next job.
		$this->queuePage([
			'type' => 'OrderedCollection',
			'first' => self::OUTBOX . '?page=1',
		]);
		$this->queuePage([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [],
			'next' => self::OUTBOX . '?page=2',
		]);
		$this->queuePage([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
			],
		]);

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX, maxPages: 2);
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertSame(self::OUTBOX . '?page=2', $checkpoint->cursor?->pageUrl);
		self::assertCount(2, $this->http->requests);

		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Completed, $checkpoint->state);
		self::assertSame(1, $checkpoint->stored);
		self::assertCount(3, $this->http->requests);
	}

	public function testUriOnlyEntriesDeferAcrossCheckpointBatches(): void
	{
		// Eight URI-only entries share a page; the per-page reference budget
		// resolves six per batch and preserves the unfinished entry in the
		// checkpoint cursor instead of dropping or re-fetching it blindly.
		$uris = [];
		for ($i = 1; $i <= 8; $i++) {
			$uris[] = 'https://remote.example/activities/create-' . $i;
		}

		$this->queuePage([
			'type' => 'OrderedCollection',
			'first' => self::OUTBOX . '?page=1',
		]);
		$this->queuePage([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => $uris,
		]);
		for ($i = 1; $i <= 6; $i++) {
			$this->queuePage($this->create('https://remote.example/activities/create-' . $i, 'https://remote.example/notes/' . $i, 'note ' . $i));
		}
		// Second batch re-reads the page, then resolves the remaining two.
		$this->queuePage([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => $uris,
		]);
		$this->queuePage($this->create('https://remote.example/activities/create-7', 'https://remote.example/notes/7', 'note 7'));
		$this->queuePage($this->create('https://remote.example/activities/create-8', 'https://remote.example/notes/8', 'note 8'));

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX, maxItems: 50, maxPages: 10);
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertSame(6, $checkpoint->stored);
		self::assertSame(self::OUTBOX . '?page=1', $checkpoint->cursor?->pageUrl);
		self::assertSame(6, $checkpoint->cursor?->itemOffset);
		self::assertSame(1, $this->queue->pendingCount());

		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Completed, $checkpoint->state);
		self::assertSame(8, $checkpoint->stored);
		self::assertSame(0, $this->queue->pendingCount());
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-8'));

		self::assertSame([
			self::OUTBOX,
			self::OUTBOX . '?page=1',
			'https://remote.example/activities/create-1',
			'https://remote.example/activities/create-2',
			'https://remote.example/activities/create-3',
			'https://remote.example/activities/create-4',
			'https://remote.example/activities/create-5',
			'https://remote.example/activities/create-6',
			self::OUTBOX . '?page=1',
			'https://remote.example/activities/create-7',
			'https://remote.example/activities/create-8',
		], array_map(
			static fn (array $request): string => $request['url'],
			$this->http->requests,
		));
	}

	public function testACyclicNextChainFailsAtTheTotalPageBudget(): void
	{
		// A `next` that points back at the same page would requeue forever;
		// the cumulative page budget fails the checkpoint instead.
		$scheduler = new RemoteBackfillScheduler(
			new RemoteOutboxBackfill(
				$this->http,
				new TestHostResolver([
					'remote.example' => ['93.184.216.34'],
					'other.example' => ['93.184.216.35'],
				]),
				$this->posts,
				new RemotePostFactory($this->clock),
				$this->following,
			),
			$this->checkpoints,
			$this->queue,
			$this->clock,
			maxTotalPages: 3,
		);

		$page = [
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
			],
			'next' => self::OUTBOX . '?page=1',
		];
		// Root + first page, then the self-referencing page fills the batch.
		for ($i = 0; $i < 10; $i++) {
			$this->queuePage($i === 0
				? ['type' => 'OrderedCollection', 'first' => self::OUTBOX . '?page=1']
				: $page);
		}

		$scheduler->schedule(self::ACTOR, self::OUTBOX, maxPages: 10);
		$handler = new RemoteOutboxBackfillJobHandler($scheduler);

		$jobs = $this->queue->reserve(1, $this->clock->now());
		self::assertCount(1, $jobs);
		$handler->handle($jobs[0]);
		$this->queue->complete($jobs[0]);

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertGreaterThanOrEqual(3, $checkpoint->pages);

		$jobs = $this->queue->reserve(1, $this->clock->now());
		self::assertCount(1, $jobs);
		$handler->handle($jobs[0]);
		$this->queue->complete($jobs[0]);

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Failed, $checkpoint->state);
		self::assertSame('page_budget_exceeded', $checkpoint->lastError);
		self::assertSame(0, $this->queue->pendingCount());
	}

	public function testAScheduleWhileRunningKeepsTheCursor(): void
	{
		$this->queuePage($this->rootPage());

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX, maxItems: 1);
		$this->scheduler->run(self::ACTOR);
		$cursor = $this->checkpoints->find(self::ACTOR)?->cursor;
		self::assertNotNull($cursor);

		// Scheduling again must not rewind the cursor to the outbox root.
		$this->scheduler->schedule(self::ACTOR, self::OUTBOX, maxItems: 50);
		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame($cursor->pageUrl, $checkpoint?->cursor?->pageUrl);
		self::assertSame($cursor->itemOffset, $checkpoint?->cursor?->itemOffset);
		self::assertSame(1, $checkpoint?->maxItems);
	}

	public function testAMissingCheckpointCompletesAsANoOp(): void
	{
		$this->handler->handle($this->job());

		self::assertSame([], $this->http->requests);
		self::assertNull($this->checkpoints->find(self::ACTOR));
	}

	public function testAMalformedPayloadIsTerminal(): void
	{
		$job = new Job(
			'job-bad',
			JobType::FEDERATION_OUTBOX_BACKFILL,
			['actor_id' => 42],
			$this->clock->now(),
		);

		try {
			$this->handler->handle($job);
			self::fail('A malformed payload was accepted.');
		} catch (InvalidJobPayloadException $exception) {
			self::assertInstanceOf(TerminalJobException::class, $exception);
		}
	}

	public function testAFetchFailureIsRethrownForTheQueueBackoff(): void
	{
		$this->http->queueResponse(new HttpResponse(503, [], 'unavailable'));

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX);

		try {
			$this->workOne();
			self::fail('A failed fetch completed the job.');
		} catch (RemoteBackfillException $exception) {
			self::assertSame('fetch_failed', $exception->reason);
		}

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Running, $checkpoint->state);
		self::assertNull($checkpoint->lastError);
	}

	public function testAPermanentRefusalFailsTheCheckpointWithoutAnotherFetch(): void
	{
		$this->queuePage([
			'type' => 'OrderedCollection',
			'first' => 'https://other.example/outbox?page=1',
		]);

		$this->scheduler->schedule(self::ACTOR, self::OUTBOX);
		$this->workOne();

		$checkpoint = $this->checkpoints->find(self::ACTOR);
		self::assertSame(RemoteBackfillState::Failed, $checkpoint->state);
		self::assertSame('pagination_scope', $checkpoint->lastError);
		self::assertSame(0, $this->queue->pendingCount());
		self::assertCount(1, $this->http->requests);
	}

	/**
	 * Reserves and runs exactly one due job, like one worker pass.
	 */
	private function workOne(): void
	{
		$jobs = $this->queue->reserve(1, $this->clock->now());
		self::assertCount(1, $jobs);

		$this->handler->handle($jobs[0]);
		$this->queue->complete($jobs[0]);
	}

	/**
	 * Runs every due job until the queue drains, like a worker loop.
	 */
	private function workAll(): void
	{
		for ($i = 0; $i < 20; $i++) {
			$jobs = $this->queue->reserve(10, $this->clock->now());
			if ($jobs === []) {
				return;
			}

			foreach ($jobs as $job) {
				$this->handler->handle($job);
				$this->queue->complete($job);
			}
		}
	}

	private function job(): Job
	{
		return new Job(
			'job-1',
			JobType::FEDERATION_OUTBOX_BACKFILL,
			['actor_id' => self::ACTOR],
			new DateTimeImmutable('2026-11-11T12:00:00Z'),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function rootPage(): array
	{
		return [
			'type' => 'OrderedCollection',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
				$this->create('https://remote.example/activities/create-2', 'https://remote.example/notes/2', 'two'),
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function pageOne(): array
	{
		return [
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
				$this->create('https://remote.example/activities/create-2', 'https://remote.example/notes/2', 'two'),
				$this->create('https://remote.example/activities/create-3', 'https://remote.example/notes/3', 'three'),
			],
			'next' => self::OUTBOX . '?page=2',
		];
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function queuePage(array $document): void
	{
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'application/activity+json'],
			json_encode($document, JSON_THROW_ON_ERROR),
		));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function create(
		string $activityId,
		string $noteId,
		string $content,
	): array {
		return [
			'id' => $activityId,
			'type' => 'Create',
			'actor' => self::ACTOR,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'published' => '2026-11-11T10:00:00Z',
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => self::ACTOR,
				'content' => $content,
				'published' => '2026-11-11T10:00:00Z',
			],
		];
	}
}
