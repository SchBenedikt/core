<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\FollowDeliveryState;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryPostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDelivery;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Domain\Federation\PostDelivery;
use AlohaSocial\Core\Domain\Federation\PostDeliveryState;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\DeliveryRetryNotAllowedException;
use AlohaSocial\Core\Service\Federation\FederationDeliveryRetryService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The dead-letter recovery path.
 *
 * A revived job keeps its id — and therefore its delivery record and its
 * stable activity id — while the queue grants it a fresh attempt budget.
 * Ownership decides who may ask; a job whose owner cannot be proven is
 * reported as absent, never retried on someone else's behalf.
 */
final class FederationDeliveryRetryServiceTest extends TestCase
{
	private const USER = 'alice';

	private FrozenClock $clock;

	private InMemoryJobQueue $queue;

	private InMemoryPostDeliveryRepository $postDeliveries;

	private InMemoryInteractionDeliveryRepository $interactionDeliveries;

	private InMemoryPostRepository $posts;

	private InMemoryFollowingRepository $following;

	private FederationDeliveryRetryService $service;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->queue = new InMemoryJobQueue($this->clock, new RandomIdGenerator());
		$this->postDeliveries = new InMemoryPostDeliveryRepository();
		$this->interactionDeliveries = new InMemoryInteractionDeliveryRepository();
		$this->posts = new InMemoryPostRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->service = new FederationDeliveryRetryService(
			$this->queue,
			$this->clock,
			$this->postDeliveries,
			$this->interactionDeliveries,
			$this->posts,
			$this->following,
		);
	}

	public function testAnUnknownIdReportsNothing(): void
	{
		self::assertNull($this->service->retry(self::USER, 'no-such-job'));
	}

	public function testANonDeliveryJobIsNotRetryableHere(): void
	{
		$job = $this->deadLetter($this->queue->push('media.fetch', []));

		self::assertNull($this->service->retry(self::USER, $job->id));
		self::assertSame(1, $this->queue->deadLetterCount());
	}

	public function testAnotherAccountsSubjectCannotRetry(): void
	{
		$job = $this->deadLetter($this->queue->push(
			JobType::FEDERATION_DELIVER,
			['inbox' => 'https://remote.example/inbox', 'activity' => [], 'key_id' => 'k'],
			null,
			JobSubject::account('bob'),
		));

		self::assertNull($this->service->retry(self::USER, $job->id));
		self::assertSame(1, $this->queue->deadLetterCount());
	}

	public function testTheOwnerRevivesTheSameJobWithAFreshBudget(): void
	{
		$job = $this->deadLetter($this->queue->push(
			JobType::FEDERATION_DELIVER,
			['inbox' => 'https://remote.example/inbox', 'activity' => ['id' => 'act-1'], 'key_id' => 'k'],
			null,
			JobSubject::account(self::USER),
		));
		$this->interactionDeliveries->record($this->interactionDelivery($job->id));
		$this->interactionDeliveries->markAbandoned($job->id, null, $this->clock->now());

		$revived = $this->service->retry(self::USER, $job->id);

		self::assertNotNull($revived);
		self::assertSame($job->id, $revived->id);
		self::assertSame(0, $revived->attempts);
		self::assertSame(0, $this->queue->deadLetterCount());
		self::assertSame(1, $this->queue->pendingCount());

		// The delivery record mirrors the reset so diagnostics show waiting.
		$delivery = $this->interactionDeliveries->findByJobId($job->id);
		self::assertSame(InteractionDeliveryState::Waiting, $delivery?->state);
		self::assertSame(0, $delivery?->attempts);
	}

	public function testOwnershipFallsBackToTheRecordedDeliveryWithoutASubject(): void
	{
		$job = $this->deadLetter($this->queue->push(
			JobType::FEDERATION_DELIVER,
			['inbox' => 'https://remote.example/inbox', 'activity' => [], 'key_id' => 'k'],
		));
		$this->interactionDeliveries->record($this->interactionDelivery($job->id));

		self::assertNull($this->service->retry('bob', $job->id));
		self::assertNotNull($this->service->retry(self::USER, $job->id));
	}

	public function testAPostDeliveryIsOwnedByThePostsAuthor(): void
	{
		$this->posts->insert(new Post(
			'post-1',
			self::USER,
			'content',
			Visibility::Public,
			$this->clock->now(),
		));
		$job = $this->deadLetter($this->queue->push(JobType::FEDERATION_DELIVER, ['inbox' => 'i', 'activity' => [], 'key_id' => 'k']));
		$this->postDeliveries->record(new PostDelivery(
			jobId: $job->id,
			postId: 'post-1',
			inbox: 'https://remote.example/inbox',
			host: 'remote.example',
			state: PostDeliveryState::Abandoned,
			attempts: 5,
			lastError: null,
			createdAt: $this->clock->now(),
			updatedAt: $this->clock->now(),
		));

		self::assertNull($this->service->retry('bob', $job->id));
		self::assertNotNull($this->service->retry(self::USER, $job->id));
		self::assertSame(PostDeliveryState::Waiting, $this->postDeliveries->findByJobId($job->id)?->state);
	}

	public function testAFollowJobNeedsAPendingAbandonedEdge(): void
	{
		$follow = $this->follow('follow-1', FollowState::Pending);
		$this->following->insert($follow);
		$this->following->updateDelivery(
			'follow-1',
			FollowDeliveryState::Abandoned,
			5,
			'gave up',
			$this->clock->now(),
		);

		$job = $this->deadLetter($this->queue->push(
			JobType::FEDERATION_FOLLOW,
			$this->followPayload('follow-1'),
			null,
			JobSubject::account(self::USER),
		));

		$revived = $this->service->retry(self::USER, $job->id);

		self::assertNotNull($revived);
		$delivery = $this->following->findById('follow-1')?->delivery;
		self::assertSame(FollowDeliveryState::Waiting, $delivery?->state);
		self::assertSame(0, $delivery?->attempts);
		// The keep-on-null rule retains the last reason: it still explains
		// why the previous delivery cycle gave up.
		self::assertSame('gave up', $delivery?->lastError);
	}

	public function testAnAcceptedFollowCannotBeRetried(): void
	{
		$this->following->insert($this->follow('follow-1', FollowState::Accepted));

		$job = $this->deadLetter($this->queue->push(
			JobType::FEDERATION_FOLLOW,
			$this->followPayload('follow-1'),
			null,
			JobSubject::account(self::USER),
		));

		$this->expectException(DeliveryRetryNotAllowedException::class);
		$this->service->retry(self::USER, $job->id);
	}

	public function testAFollowUndoJobIsRetryableWithoutAnEdgeCheck(): void
	{
		$job = $this->deadLetter($this->queue->push(
			JobType::FEDERATION_FOLLOW,
			$this->followPayload('follow-gone', 'undo'),
			null,
			JobSubject::account(self::USER),
		));

		self::assertNotNull($this->service->retry(self::USER, $job->id));
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function deadLetter(Job $job): Job
	{
		$reserved = $this->queue->reserve(10, $this->clock->now());
		$target = null;
		foreach ($reserved as $candidate) {
			if ($candidate->id === $job->id) {
				$target = $candidate;
			}
		}
		self::assertNotNull($target);
		$this->queue->deadLetter($target, new RuntimeException('terminal'), $this->clock->now());

		return $target;
	}

	private function interactionDelivery(string $jobId): InteractionDelivery
	{
		return new InteractionDelivery(
			jobId: $jobId,
			subjectId: self::USER,
			actorId: 'https://remote.example/actors/bob',
			objectId: 'https://remote.example/posts/1',
			activityId: 'https://localhost:8080/users/alice/likes/1',
			activityType: 'Like',
			inbox: 'https://remote.example/inbox',
			host: 'remote.example',
			state: InteractionDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $this->clock->now(),
			updatedAt: $this->clock->now(),
		);
	}

	private function follow(string $id, FollowState $state): FollowedActor
	{
		return new FollowedActor(
			id: $id,
			localUserId: self::USER,
			actorId: 'https://remote.example/users/bob',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: $state,
			followActivityId: 'https://localhost:8080/follow/1',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function followPayload(string $followId, string $operation = 'follow'): array
	{
		return [
			'operation' => $operation,
			'follow_id' => $followId,
			'inbox' => 'https://remote.example/users/bob/inbox',
			'activity' => ['id' => 'https://localhost:8080/follow/1'],
			'key_id' => 'key',
		];
	}
}
