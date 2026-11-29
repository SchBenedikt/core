<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\ReplyAuthorizationNotFoundException;
use AlohaSocial\Core\Service\ReplyPolicyService;
use AlohaSocial\Core\Service\ReplyRequestService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class ReplyRequestServiceTest extends TestCase
{
	private const AUTHOR = 'https://social.example/@alice';

	private const REPLYER = 'https://remote.example/@carol';

	private const TARGET = 'https://social.example/api/v1/posts/post-1';

	private const REPLY = 'https://remote.example/notes/reply-1';

	private InMemoryPostRepository $posts;

	private InMemoryReplyGrantRepository $grants;

	private InMemoryJobQueue $queue;

	private ActivityFactory $activities;

	private ReplyRequestService $service;

	protected function setUp(): void
	{
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->posts = new InMemoryPostRepository();
		$this->grants = new InMemoryReplyGrantRepository();
		$this->queue = new InMemoryJobQueue($clock, new RandomIdGenerator());
		$this->activities = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]));
		$this->service = new ReplyRequestService(
			$this->posts,
			$this->grants,
			$this->queue,
			$this->activities,
			$clock,
			new ReplyPolicyService($this->activities),
		);
	}

	public function testAnAllowedRequestIsAnsweredWithAcceptAndAGrant(): void
	{
		$this->posts->insert($this->post());

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());

		$jobs = $this->queue->pending();
		self::assertCount(1, $jobs);
		self::assertSame(JobType::FEDERATION_DELIVER, $jobs[0]->type);
		self::assertSame('https://remote.example/inbox', $jobs[0]->payload['inbox']);

		$activity = $jobs[0]->payload['activity'];
		self::assertSame('Accept', $activity['type']);
		self::assertSame(self::AUTHOR, $activity['actor']);
		self::assertSame([self::REPLYER], $activity['to']);
		$grantId = ReplyRequestService::grantId(self::TARGET, self::REPLY);
		self::assertSame(
			'https://social.example/api/v1/reply-authorizations/' . $grantId,
			$activity['result'],
		);
		self::assertSame($this->request(), $activity['object']);

		$grant = $this->grants->find($grantId);
		self::assertNotNull($grant);
		self::assertSame(self::REPLY, $grant->replyObjectId);
		self::assertSame(self::TARGET, $grant->targetObjectId);
		self::assertSame('alice', $grant->authorId);
	}

	public function testARequestTheRuleRefusesIsAnsweredWithReject(): void
	{
		$this->posts->insert($this->post(replyRule: 'nobody'));

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());

		$jobs = $this->queue->pending();
		self::assertCount(1, $jobs);
		$activity = $jobs[0]->payload['activity'];
		self::assertSame('Reject', $activity['type']);
		self::assertSame([self::REPLYER], $activity['to']);
		self::assertSame([], $this->grants->all());
	}

	public function testAUriOnlyInstrumentIsRejected(): void
	{
		$this->posts->insert($this->post());
		$request = $this->request();
		$request['instrument'] = self::REPLY;

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $request);

		$jobs = $this->queue->pending();
		self::assertCount(1, $jobs);
		self::assertSame('Reject', $jobs[0]->payload['activity']['type']);
	}

	public function testAnEmbeddedReplyOfAnotherActorIsIgnored(): void
	{
		$this->posts->insert($this->post());
		$request = $this->request();
		$request['instrument']['attributedTo'] = 'https://remote.example/@mallory';

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $request);

		self::assertCount(0, $this->queue->pending());
	}

	public function testAnEmbeddedReplyToAnotherTargetIsIgnored(): void
	{
		$this->posts->insert($this->post());
		$request = $this->request();
		$request['instrument']['inReplyTo'] = 'https://social.example/api/v1/posts/other';

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $request);

		self::assertCount(0, $this->queue->pending());
	}

	public function testARequestNotAddressedToTheAuthorIsIgnored(): void
	{
		$this->posts->insert($this->post());
		$request = $this->request();
		$request['to'] = ['https://social.example/@bob'];

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $request);

		self::assertCount(0, $this->queue->pending());
	}

	public function testARequestForAPrivateTargetIsRejected(): void
	{
		$this->posts->insert($this->post(visibility: Visibility::Followers));

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());

		$jobs = $this->queue->pending();
		self::assertCount(1, $jobs);
		self::assertSame('Reject', $jobs[0]->payload['activity']['type']);
	}

	public function testARequestForAForeignTargetIsIgnored(): void
	{
		$this->posts->insert($this->post());
		$request = $this->request();
		$request['object'] = 'https://other.example/api/v1/posts/post-1';

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $request);

		self::assertCount(0, $this->queue->pending());
	}

	public function testARequestSignedByAnotherActorIsIgnored(): void
	{
		$this->posts->insert($this->post());
		$request = $this->request();
		$request['actor'] = 'https://remote.example/@mallory';

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $request);

		self::assertCount(0, $this->queue->pending());
	}

	public function testARepeatedRequestReusesTheGrant(): void
	{
		$this->posts->insert($this->post());

		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());
		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());

		self::assertCount(2, $this->queue->pending());
		$grantId = ReplyRequestService::grantId(self::TARGET, self::REPLY);
		$authorization = 'https://social.example/api/v1/reply-authorizations/' . $grantId;
		self::assertSame($authorization, $this->queue->pending()[0]->payload['activity']['result']);
		self::assertSame($authorization, $this->queue->pending()[1]->payload['activity']['result']);
		self::assertCount(1, $this->grants->all());
	}

	public function testTheAuthorizationDocumentResolvesTheGrant(): void
	{
		$this->posts->insert($this->post());
		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());

		$grantId = ReplyRequestService::grantId(self::TARGET, self::REPLY);
		$document = $this->service->authorizationDocument($grantId);

		self::assertSame('ReplyAuthorization', $document['type']);
		self::assertSame(self::AUTHOR, $document['attributedTo']);
		self::assertSame(self::REPLY, $document['interactingObject']);
		self::assertSame(self::TARGET, $document['interactionTarget']);
		self::assertSame(
			'https://social.example/api/v1/reply-authorizations/' . $grantId,
			$document['id'],
		);
	}

	public function testTheAuthorizationDocumentVanishesWhenTheRuleTightens(): void
	{
		$this->posts->insert($this->post());
		$this->service->handleReplyRequest(self::REPLYER, 'https://remote.example/inbox', $this->request());

		$grantId = ReplyRequestService::grantId(self::TARGET, self::REPLY);
		// The author narrows the rule after the grant was issued.
		$this->posts->update($this->post(replyRule: 'nobody'));

		$this->expectException(ReplyAuthorizationNotFoundException::class);
		$this->service->authorizationDocument($grantId);
	}

	public function testAnUnknownGrantIsNotFound(): void
	{
		$this->expectException(ReplyAuthorizationNotFoundException::class);
		$this->service->authorizationDocument('missing');
	}

	private function post(
		Visibility $visibility = Visibility::Public,
		string $replyRule = 'everyone',
	): Post {
		return new Post(
			'post-1',
			'alice',
			'hello',
			$visibility,
			Time::parse('2026-11-11T10:00:00Z'),
			replyRule: $replyRule,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function request(): array
	{
		return [
			'@context' => ['https://www.w3.org/ns/activitystreams'],
			'id' => 'https://remote.example/activities/reply-request-1',
			'type' => 'ReplyRequest',
			'actor' => self::REPLYER,
			'object' => self::TARGET,
			'instrument' => [
				'$type' => 'Note',
				'id' => self::REPLY,
				'type' => 'Note',
				'attributedTo' => self::REPLYER,
				'inReplyTo' => self::TARGET,
				'content' => 'a reply',
			],
			'to' => [self::AUTHOR],
			'cc' => [],
		];
	}
}
