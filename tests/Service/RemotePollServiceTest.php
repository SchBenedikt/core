<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Moderation\InMemoryModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\InMemoryPollVoteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\RemoteFetcher;
use AlohaSocial\Core\Service\Federation\RemotePollException;
use AlohaSocial\Core\Service\Federation\RemotePollService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\Federation\RemotePostFactory;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

/**
 * Remote Question import, optimistic voting, signed delivery and inbound
 * votes on local polls.
 */
final class RemotePollServiceTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private FrozenClock $clock;

	private InMemoryJobQueue $queue;

	private InMemoryPostRepository $posts;

	private InMemoryPollVoteRepository $localVotes;

	private RemotePollRepository $polls;

	private RemotePollVoteRepository $votes;

	private InMemoryInboundBlockRepository $inboundBlocks;

	private InMemoryFollowerRepository $followers;

	private InMemoryFollowingRepository $following;

	private InMemoryBlockRepository $blocks;

	private RemotePollService $service;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->queue = new InMemoryJobQueue($this->clock, new SequenceIdGenerator('job-'));
		$this->posts = new InMemoryPostRepository();
		$this->localVotes = new InMemoryPollVoteRepository($this->posts);
		$this->polls = new InMemoryRemotePollRepository();
		$this->votes = new InMemoryRemotePollVoteRepository();
		$this->inboundBlocks = new InMemoryInboundBlockRepository();
		$this->followers = new InMemoryFollowerRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->blocks = new InMemoryBlockRepository();

		$this->service = $this->makeService();
	}

	private function makeService(?ModerationPolicy $moderation = null): RemotePollService
	{
		return new RemotePollService(
			$this->polls,
			$this->votes,
			$this->localVotes,
			$this->posts,
			new ActivityFactory(new ArrayConfig(['social' => ['instance.url' => 'https://localhost:8080']])),
			$this->queue,
			new class () implements ActorInboxResolver {
				public function inboxFor(string $actorId): ?string
				{
					return 'https://remote.example/users/bob/inbox';
				}
			},
			$this->clock,
			$this->inboundBlocks,
			$this->followers,
			new RemotePostAccess($this->following, $this->blocks, $this->inboundBlocks),
			moderation: $moderation,
		);
	}

	public function testAQuestionIsImportedWithOptionsAndACloseJob(): void
	{
		$poll = $this->import($this->question());

		self::assertSame('Lunch?', $poll->title);
		self::assertFalse($poll->multiple);
		self::assertSame(['Pizza', 'Sushi'], array_map(
			static fn ($option): string => $option->title,
			$poll->options,
		));
		self::assertSame(4, $poll->votesCount());
		self::assertSame('2026-12-01T12:00:00Z', Time::format($poll->endsAt));
		self::assertSame(1, $this->queue->pendingCount());
	}

	public function testAnAnyOfQuestionIsMultipleChoice(): void
	{
		$question = $this->question();
		$question['anyOf'] = $question['oneOf'];
		unset($question['oneOf']);

		self::assertTrue($this->import($question)->multiple);
	}

	public function testAMalformedQuestionIsRefused(): void
	{
		$question = $this->question();
		$question['oneOf'] = [['name' => 'Only one']];

		$this->expectException(InboxRejectedException::class);

		$this->import($question);
	}

	public function testAnInvalidEndTimeIsRefused(): void
	{
		$question = $this->question();
		$question['endTime'] = 'soon';

		$this->expectException(InboxRejectedException::class);

		$this->import($question);
	}

	public function testAVoteIsStoredOptimisticallyAndDelivered(): void
	{
		$this->import($this->question());

		$poll = $this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());

		self::assertTrue($poll['voted']);
		self::assertSame([0], $poll['own_votes']);
		self::assertSame('queued', $poll['delivery']);
		self::assertSame(4, $poll['options'][0]['votes_count']);
		self::assertSame(5, $poll['votes_count']);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		$voteJob = null;
		foreach ($jobs as $job) {
			if ($job->type === JobType::FEDERATION_DELIVER) {
				$voteJob = $job;
			}
		}

		self::assertNotNull($voteJob);
		self::assertSame('Pizza', $voteJob->payload['activity']['object']['name']);
		self::assertSame('https://remote.example/questions/1', $voteJob->payload['activity']['object']['inReplyTo']);
		self::assertSame('https://remote.example/users/bob/inbox', $voteJob->payload['inbox']);
	}

	public function testAVoteToASuspendedAuthorIsRecordedButNotDelivered(): void
	{
		$this->import($this->question());

		$actions = new InMemoryModerationActionRepository();
		$actions->insert(new ModerationAction(
			'm1',
			ModerationActionKind::SuspendActor,
			self::ACTOR,
			null,
			'admin',
			null,
			$this->clock->now(),
		));
		$service = $this->makeService(new StoredModerationPolicy($actions));

		$poll = $service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());

		self::assertTrue($poll['voted']);
		self::assertSame('failed', $poll['delivery']);
		foreach ($this->queue->pending() as $job) {
			self::assertNotSame(JobType::FEDERATION_DELIVER, $job->type);
		}
	}

	public function testAReceivedBlockPreventsAnOutgoingRemotePollVote(): void
	{
		$this->import($this->question());
		$this->inboundBlocks->block('alice', self::ACTOR, 'https://remote.example/activities/block-alice');
		$pending = $this->queue->pendingCount();

		try {
			$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());
			self::fail('A remote poll vote to an actor that blocked the account must be refused.');
		} catch (RemotePollException $exception) {
			self::assertSame(403, $exception->status);
			self::assertSame('blocked_actor', $exception->reason);
		}

		self::assertNull($this->votes->find('https://remote.example/questions/1', 'alice'));
		self::assertSame($pending, $this->queue->pendingCount());
	}

	public function testASingleChoiceVoteRefusesTwoOptions(): void
	{
		$this->import($this->question());

		$this->expectException(RemotePollException::class);
		$this->expectExceptionMessage('one choice');

		$this->service->vote('alice', 'https://remote.example/questions/1', [0, 1], $this->clock->now());
	}

	public function testAMultipleChoiceVoteAcceptsTwoOptionsAndOneNotePerChoice(): void
	{
		$question = $this->question();
		$question['anyOf'] = $question['oneOf'];
		unset($question['oneOf']);
		$this->import($question);

		$poll = $this->service->vote('alice', 'https://remote.example/questions/1', [0, 1], $this->clock->now());

		self::assertSame([0, 1], $poll['own_votes']);
		self::assertSame(2, $this->countDeliveryJobs());
	}

	public function testAnIdenticalRetryDoesNotQueueAgainAndADifferentVoteIsRefused(): void
	{
		$this->import($this->question());
		$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());

		$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());
		self::assertSame(1, $this->countDeliveryJobs());

		$this->expectException(RemotePollException::class);
		$this->expectExceptionMessage('already voted');

		$this->service->vote('alice', 'https://remote.example/questions/1', [1], $this->clock->now());
	}

	public function testVotingAfterTheEndIsRefused(): void
	{
		$this->import($this->question());
		$this->clock->set(Time::parse('2026-12-01T12:00:00Z'));

		$this->expectException(RemotePollException::class);
		$this->expectExceptionMessage('ended');

		$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());
	}

	public function testClosingAPollIsIdempotent(): void
	{
		$this->import($this->question());
		$afterEnd = Time::parse('2026-12-02T00:00:00Z');

		self::assertTrue($this->service->close('https://remote.example/questions/1', $afterEnd));
		self::assertFalse($this->service->close('https://remote.example/questions/1', $afterEnd));
		self::assertTrue($this->service->present('https://remote.example/questions/1', null)['closed']);
	}

	public function testPeerCountsAreNotDoubledByAnAlreadyReflectedLocalVote(): void
	{
		$this->import($this->question());
		$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());

		// The origin publishes a revision whose totals already include the
		// delivered vote; overlaying it again would count alice twice.
		$updated = $this->question();
		$updated['oneOf'][0]['replies']['totalItems'] = 1;
		$this->import($updated, Time::parse('2026-11-11T11:00:00Z'));

		$poll = $this->service->present('https://remote.example/questions/1', 'alice');
		self::assertSame(1, $poll['options'][0]['votes_count']);
		self::assertSame([0], $poll['own_votes']);
	}

	public function testAPendingLocalVoteStillCountsWhenThePeerSnapshotPredatesIt(): void
	{
		$this->import($this->question(), Time::parse('2026-11-11T09:00:00Z'));
		$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());

		$poll = $this->service->present('https://remote.example/questions/1', 'alice');
		// The peer reports 3 votes on option one; alice's pending vote overlays it.
		self::assertSame(4, $poll['options'][0]['votes_count']);
		self::assertSame(5, $poll['votes_count']);
	}

	public function testTheCloseJobMarksAnImportedPollClosed(): void
	{
		$this->import($this->question());
		$this->clock->set(Time::parse('2026-12-02T00:00:00Z'));

		$handler = new \AlohaSocial\Core\Service\Federation\RemotePollCloseHandler($this->service, $this->clock);
		$handler->handle(new Job('close-1', JobType::POLL_CLOSE, ['object_id' => 'https://remote.example/questions/1'], $this->clock->now()));

		self::assertTrue($this->service->present('https://remote.example/questions/1', null)['closed']);
		self::assertNotNull($this->polls->find('https://remote.example/questions/1')?->closedAt);
	}

	public function testTheCloseJobRefusesAMissingObjectId(): void
	{
		$handler = new \AlohaSocial\Core\Service\Federation\RemotePollCloseHandler($this->service, $this->clock);

		$this->expectException(\AlohaSocial\Core\Service\Federation\InvalidJobPayloadException::class);
		$handler->handle(new Job('close-2', JobType::POLL_CLOSE, [], $this->clock->now()));
	}

	public function testASignedVoteOnALocalPollIsRecordedNotImported(): void
	{
		$post = $this->localPoll('post-1');
		$this->posts->insert($post);

		$recorded = $this->service->recordInboundVote(
			$this->remoteActor(),
			$this->voteNote($post->id, 'Yes'),
			$this->clock->now(),
		);

		self::assertTrue($recorded);
		$vote = $this->localVotes->find('post-1', self::ACTOR);
		self::assertNotNull($vote);
		self::assertSame([0], $vote->positions);
	}

	public function testAReplayedLocalVoteIsIdempotentAndADifferentChoiceIsRefused(): void
	{
		$post = $this->localPoll('post-1');
		$this->posts->insert($post);

		self::assertTrue($this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now()));
		self::assertTrue($this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now()));

		$this->expectException(InboxRejectedException::class);
		$this->expectExceptionMessage('already voted');

		$this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'No'), $this->clock->now());
	}

	public function testADistinctChoiceExtendsAMultipleChoiceBallot(): void
	{
		$post = $this->localPoll('post-1', multiple: true);
		$this->posts->insert($post);

		self::assertTrue($this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now()));
		self::assertTrue($this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'No'), $this->clock->now()));
		// A replayed choice stays a no-op and does not count twice.
		self::assertTrue($this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now()));

		$vote = $this->localVotes->find('post-1', self::ACTOR);
		self::assertNotNull($vote);
		self::assertSame([0, 1], $vote->positions);

		$poll = $this->posts->find('post-1')?->poll;
		self::assertNotNull($poll);
		self::assertSame(2, $poll->votesCount);
		self::assertSame(1, $poll->votersCount);
		self::assertSame(1, $poll->options[0]->votesCount);
		self::assertSame(1, $poll->options[1]->votesCount);
	}

	public function testAFollowersOnlyPollNeedsAnAcceptedFollow(): void
	{
		$post = $this->localPoll('post-1', visibility: Visibility::Followers);
		$this->posts->insert($post);

		try {
			$this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now());
			self::fail('A stranger must not vote in a followers-only poll.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('not_authorized', $exception->reason);
		}

		$this->followers->insert(new Follower(
			id: 'f-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Pending,
		));

		try {
			$this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now());
			self::fail('A pending follow must not authorize a vote.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('not_authorized', $exception->reason);
		}

		self::assertTrue($this->followers->updateState('f-1', 'alice', FollowState::Pending, FollowState::Accepted));

		self::assertTrue($this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now()));
		self::assertNotNull($this->localVotes->find('post-1', self::ACTOR));
	}

	public function testADirectPollNeverAcceptsARemoteBallot(): void
	{
		$post = $this->localPoll('post-1', visibility: Visibility::Direct);
		$this->posts->insert($post);

		$this->expectException(InboxRejectedException::class);
		$this->expectExceptionMessage('may not vote');

		$this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now());
	}

	public function testAReplyToAPostWithoutAPollIsNotAVote(): void
	{
		$this->posts->insert(new Post(
			id: 'post-2',
			authorId: 'alice',
			content: 'No poll here',
			visibility: Visibility::Public,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
		));

		self::assertFalse($this->service->recordInboundVote(
			$this->remoteActor(),
			$this->voteNote('post-2', 'Yes'),
			$this->clock->now(),
		));
	}

	public function testAVoteOnAnExpiredLocalPollIsRefused(): void
	{
		$this->posts->insert($this->localPoll('post-1', Time::parse('2026-11-10T10:00:00Z')));

		$this->expectException(InboxRejectedException::class);
		$this->expectExceptionMessage('ended');

		$this->service->recordInboundVote($this->remoteActor(), $this->voteNote('post-1', 'Yes'), $this->clock->now());
	}

	public function testAnOlderRevisionArrivingLateCannotRollBackANewerOne(): void
	{
		$v1 = $this->question();
		$v1['endTime'] = '2026-11-20T00:00:00Z';
		$this->import($v1, Time::parse('2026-11-11T09:00:00Z'));

		$v2 = $this->question();
		$v2['endTime'] = '2026-12-01T00:00:00Z';
		$this->import($v2, Time::parse('2026-11-11T11:00:00Z'));

		// The stale first revision is delivered after the newer one; receive
		// order must not decide which view wins.
		$this->import($v1, Time::parse('2026-11-11T10:00:00Z'));

		$poll = $this->polls->find('https://remote.example/questions/1');
		self::assertNotNull($poll);
		self::assertEquals(Time::parse('2026-12-01T00:00:00Z'), $poll->endsAt);
		self::assertEquals(Time::parse('2026-11-11T11:00:00Z'), $poll->updatedAt);
	}

	public function testAStaleCloseJobCannotCloseAPollWhoseDeadlineWasExtended(): void
	{
		$v1 = $this->question();
		$v1['endTime'] = '2026-11-11T12:00:00Z';
		$this->import($v1, Time::parse('2026-11-11T09:00:00Z'));

		$v2 = $this->question();
		$v2['endTime'] = '2026-11-13T00:00:00Z';
		$this->import($v2, Time::parse('2026-11-11T10:30:00Z'));

		// The job scheduled for the first deadline fires after the extension.
		self::assertFalse($this->service->close(
			'https://remote.example/questions/1',
			Time::parse('2026-11-11T13:00:00Z'),
		));
		self::assertNull($this->polls->find('https://remote.example/questions/1')?->closedAt);

		self::assertTrue($this->service->close(
			'https://remote.example/questions/1',
			Time::parse('2026-11-13T00:00:01Z'),
		));
	}

	public function testARevisionThatReordersOptionsIsRefusedOnceALocalVoteExists(): void
	{
		$this->import($this->question());
		$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());

		$reordered = $this->question();
		$reordered['oneOf'] = array_reverse($reordered['oneOf']);
		$reordered['endTime'] = '2026-12-02T00:00:00Z';

		$poll = $this->import($reordered, Time::parse('2026-11-11T11:00:00Z'));

		// Position 0 still means Pizza: the stored ballot is not reinterpreted.
		self::assertSame('Pizza', $poll->optionTitle(0));
		self::assertEquals(Time::parse('2026-12-01T12:00:00Z'), $poll->endsAt);
	}

	public function testARevisionThatRemovesAnOptionIsRefusedOnceALocalVoteExists(): void
	{
		$this->import($this->question());
		$this->service->vote('alice', 'https://remote.example/questions/1', [1], $this->clock->now());

		$shrunk = $this->question();
		$shrunk['oneOf'] = [$shrunk['oneOf'][0]];
		$shrunk['oneOf'][] = ['type' => 'Note', 'name' => 'Pasta', 'replies' => ['type' => 'Collection', 'totalItems' => 0]];
		$shrunk['endTime'] = '2026-12-02T00:00:00Z';

		$poll = $this->import($shrunk, Time::parse('2026-11-11T11:00:00Z'));

		self::assertSame(['Pizza', 'Sushi'], array_map(
			static fn ($option): string => $option->title,
			$poll->options,
		));
	}

	public function testARevisionMayChangeOptionsBeforeAnyLocalVote(): void
	{
		$this->import($this->question());

		$changed = $this->question();
		$changed['oneOf'] = [
			['type' => 'Note', 'name' => 'Pizza', 'replies' => ['type' => 'Collection', 'totalItems' => 9]],
			['type' => 'Note', 'name' => 'Pasta', 'replies' => ['type' => 'Collection', 'totalItems' => 2]],
		];
		$changed['endTime'] = '2026-12-02T00:00:00Z';

		$poll = $this->import($changed, Time::parse('2026-11-11T11:00:00Z'));

		self::assertSame(['Pizza', 'Pasta'], array_map(
			static fn ($option): string => $option->title,
			$poll->options,
		));
		self::assertEquals(Time::parse('2026-12-02T00:00:00Z'), $poll->endsAt);
	}

	public function testRepeatedRevisionsCoalesceIntoOneCloseJob(): void
	{
		$v1 = $this->question();
		$v1['endTime'] = '2026-11-20T00:00:00Z';
		$this->import($v1, Time::parse('2026-11-11T09:00:00Z'));

		$v2 = $this->question();
		$v2['endTime'] = '2026-11-21T00:00:00Z';
		$this->import($v2, Time::parse('2026-11-11T10:00:00Z'));

		$v3 = $this->question();
		$v3['endTime'] = '2026-11-22T00:00:00Z';
		$this->import($v3, Time::parse('2026-11-11T11:00:00Z'));

		// Only due jobs are reservable; move past the latest deadline.
		$this->clock->advance(2_000_000);

		$closeJobs = 0;
		foreach ($this->queue->reserve(10, $this->clock->now()) as $job) {
			if ($job->type === JobType::POLL_CLOSE) {
				$closeJobs++;
				self::assertSame('2026-11-22T00:00:00Z', Time::format($job->availableAt));
			}
		}

		self::assertSame(1, $closeJobs);
	}

	public function testAFollowersOnlyPollRequiresAnAcceptedFollow(): void
	{
		$poll = $this->import($this->question(), to: [self::ACTOR . '/followers']);

		self::assertSame(Visibility::Followers, $poll->audience);
		self::assertSame(
			Visibility::Followers,
			$this->polls->find('https://remote.example/questions/1')?->audience,
		);

		foreach ([null, 'alice', 'carol'] as $viewerId) {
			try {
				$this->service->present('https://remote.example/questions/1', $viewerId);
				self::fail('A followers-only poll must not be readable without an accepted follow.');
			} catch (RemotePollException $exception) {
				self::assertSame('not_found', $exception->reason);
			}
		}

		try {
			$this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());
			self::fail('A followers-only poll must not accept votes without an accepted follow.');
		} catch (RemotePollException $exception) {
			self::assertSame('not_found', $exception->reason);
		}

		$this->following->insert(new FollowedActor(
			id: 'follow-1',
			localUserId: 'alice',
			actorId: self::ACTOR,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
		));

		$presented = $this->service->present('https://remote.example/questions/1', 'alice');
		self::assertSame('Lunch?', $presented['title']);

		$voted = $this->service->vote('alice', 'https://remote.example/questions/1', [0], $this->clock->now());
		self::assertSame([0], $voted['own_votes']);
	}

	public function testABlockHidesEvenAPublicPoll(): void
	{
		$this->import($this->question());
		$this->blocks->insert(new Block('block-1', 'alice', self::ACTOR, $this->clock->now()));

		try {
			$this->service->present('https://remote.example/questions/1', 'alice');
			self::fail('A blocked actor’s poll must stay hidden.');
		} catch (RemotePollException $exception) {
			self::assertSame('not_found', $exception->reason);
		}
	}

	public function testARevisionWithoutAudienceSignalKeepsTheStoredAudience(): void
	{
		$this->import($this->question(), to: [self::ACTOR . '/followers']);

		// A later delivery whose post row carries no audience claim must not
		// silently widen the stored followers-only poll to unknown-or-public.
		$bare = new RemotePost(
			activityId: 'https://remote.example/activities/2',
			objectId: 'https://remote.example/questions/1',
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'Lunch?',
			contentWarning: null,
			publishedAt: $this->clock->now(),
		);
		$this->service->importQuestion(
			$bare,
			$this->question(),
			'https://remote.example/activities/2',
			$this->clock->now(),
			Time::parse('2026-11-11T11:00:00Z'),
		);

		$poll = $this->polls->find('https://remote.example/questions/1');
		self::assertNotNull($poll);
		self::assertSame(Visibility::Followers, $poll->audience);
	}

	/**
	 * @param array<string, mixed> $question
	 */
	private function import(
		array $question,
		?\DateTimeImmutable $revisedAt = null,
		?array $to = null,
	): \AlohaSocial\Core\Domain\Federation\RemotePoll {
		$factory = new RemotePostFactory($this->clock);
		$post = $factory->fromCreate(self::ACTOR, [
			'id' => 'https://remote.example/activities/1',
			'type' => 'Create',
			'actor' => self::ACTOR,
			'to' => $to ?? ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => $question,
		]);

		return $this->service->importQuestion(
			$post,
			$question,
			'https://remote.example/activities/1',
			$this->clock->now(),
			$revisedAt,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function question(): array
	{
		return [
			'id' => 'https://remote.example/questions/1',
			'type' => 'Question',
			'name' => 'Lunch?',
			'oneOf' => [
				['type' => 'Note', 'name' => 'Pizza', 'replies' => ['type' => 'Collection', 'totalItems' => 3]],
				['type' => 'Note', 'name' => 'Sushi', 'replies' => ['type' => 'Collection', 'totalItems' => 1]],
			],
			'endTime' => '2026-12-01T12:00:00Z',
			'attributedTo' => self::ACTOR,
		];
	}

	private function localPoll(string $id, ?\DateTimeImmutable $expiresAt = null, bool $multiple = false, Visibility $visibility = Visibility::Public): Post
	{
		return new Post(
			id: $id,
			authorId: 'alice',
			content: 'Vote',
			visibility: $visibility,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			poll: new Poll(
				options: [new PollOption('Yes'), new PollOption('No')],
				multiple: $multiple,
				hideTotals: false,
				expiresAt: $expiresAt ?? Time::parse('2026-12-01T12:00:00Z'),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function voteNote(string $postId, string $choice): array
	{
		return [
			'id' => 'https://remote.example/notes/vote-' . $choice,
			'type' => 'Note',
			'attributedTo' => self::ACTOR,
			'inReplyTo' => 'https://localhost:8080/api/v1/posts/' . $postId,
			'name' => $choice,
		];
	}

	private function remoteActor(): RemoteActor
	{
		return new RemoteActor(self::ACTOR, self::ACTOR . '#main-key', 'https://remote.example/users/bob/inbox', 'pem');
	}

	public function testPresentFetchesAMissingPublicQuestionOnceAndStoresIt(): void
	{
		$http = new FakeHttpClient();
		$document = $this->question();
		$document['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		$http->queueResponse(new HttpResponse(200, ['content-type' => 'application/activity+json'], json_encode($document, JSON_THROW_ON_ERROR)));
		$service = $this->makeFetchService($http);

		$presented = $service->present('https://remote.example/questions/1', 'alice');
		self::assertSame('Lunch?', $presented['title']);
		self::assertSame(4, $presented['votes_count']);
		self::assertNotNull($this->polls->find('https://remote.example/questions/1'));

		$service->present('https://remote.example/questions/1', 'alice');
		self::assertCount(1, $http->requests);
	}

	public function testPresentRefusesAFetchedDocumentWithAMismatchedId(): void
	{
		$http = new FakeHttpClient();
		$document = $this->question();
		$document['id'] = 'https://remote.example/questions/someone-else';
		$document['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
		$http->queueResponse(new HttpResponse(200, [], json_encode($document, JSON_THROW_ON_ERROR)));
		$service = $this->makeFetchService($http);

		try {
			$service->present('https://remote.example/questions/1', 'alice');
			self::fail('A mismatched fetched id must read as not found.');
		} catch (RemotePollException $exception) {
			self::assertSame('not_found', $exception->reason);
		}
		self::assertNull($this->polls->find('https://remote.example/questions/1'));
	}

	public function testPresentDoesNotFetchWhenTheKillSwitchIsOff(): void
	{
		$http = new FakeHttpClient();
		$service = $this->makeFetchService($http, false);

		try {
			$service->present('https://remote.example/questions/1', 'alice');
			self::fail('A disabled fetch must read as not found.');
		} catch (RemotePollException $exception) {
			self::assertSame('not_found', $exception->reason);
		}
		self::assertSame([], $http->requests);
	}

	public function testPresentReadsAFetchedFollowersOnlyPollAsNotFoundForANonFollower(): void
	{
		$http = new FakeHttpClient();
		$document = $this->question();
		$document['to'] = [self::ACTOR . '/followers'];
		$http->queueResponse(new HttpResponse(200, [], json_encode($document, JSON_THROW_ON_ERROR)));
		$service = $this->makeFetchService($http);

		try {
			$service->present('https://remote.example/questions/1', 'alice');
			self::fail('A followers-only fetched poll must not leak to a non-follower.');
		} catch (RemotePollException $exception) {
			self::assertSame('not_found', $exception->reason);
		}
	}

	private function makeFetchService(FakeHttpClient $http, bool $fetchEnabled = true): RemotePollService
	{
		$config = new ArrayConfig(['social' => [
			'instance.url' => 'https://localhost:8080',
			'polls.remote_fetch_enabled' => $fetchEnabled ? 'true' : 'false',
		]]);

		return new RemotePollService(
			$this->polls,
			$this->votes,
			$this->localVotes,
			$this->posts,
			new ActivityFactory(new ArrayConfig(['social' => ['instance.url' => 'https://localhost:8080']])),
			$this->queue,
			new class () implements ActorInboxResolver {
				public function inboxFor(string $actorId): ?string
				{
					return 'https://remote.example/users/bob/inbox';
				}
			},
			$this->clock,
			$this->inboundBlocks,
			$this->followers,
			new RemotePostAccess($this->following, $this->blocks, $this->inboundBlocks),
			fetcher: new RemoteFetcher($http, new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			config: $config,
		);
	}

	private function countDeliveryJobs(): int
	{
		$count = 0;
		foreach ($this->queue->reserve(20, $this->clock->now()) as $job) {
			if ($job->type === JobType::FEDERATION_DELIVER) {
				$count++;
			}
		}

		return $count;
	}
}
