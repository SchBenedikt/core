<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\ReplyRule;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\InMemoryAccountListRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\ReplyPolicyService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

/**
 * The allow/deny half of the reply policy: the stored rule for one author,
 * the grantee snapshot for the wire, and the answer for a local or a remote
 * replier.
 */
final class ReplyPolicyServiceTest extends TestCase
{
	private const BOB = 'https://remote.example/users/bob';

	private ActivityFactory $activities;

	private InMemoryFollowerRepository $followerEdges;

	private InMemoryFollowingRepository $followingEdges;

	private FollowerService $followers;

	private FollowingService $following;

	private AccountListService $lists;

	private ReplyPolicyService $service;

	protected function setUp(): void
	{
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$ids = new SequenceIdGenerator('id-');
		$this->activities = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]));
		$this->followerEdges = new InMemoryFollowerRepository();
		$this->followingEdges = new InMemoryFollowingRepository();
		$this->followers = new FollowerService($this->followerEdges, $clock, $ids);
		$this->following = new FollowingService($this->followingEdges, $clock, $ids, $this->activities, null);
		$relationships = new LocalRelationshipService(
			$this->followerEdges,
			$this->following,
			$this->followers,
			new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave']),
			$this->activities,
		);
		$this->lists = new AccountListService(new InMemoryAccountListRepository(), $clock, $ids);
		$this->service = new ReplyPolicyService(
			$this->activities,
			$relationships,
			$this->followers,
			$this->following,
			$this->lists,
		);
	}

	public function testRuleForAuthorNormalizesAndKeepsOwnedLists(): void
	{
		self::assertSame(ReplyRule::EVERYONE, $this->service->ruleForAuthor('alice', null));
		self::assertSame('followers,mentioned', $this->service->ruleForAuthor('alice', 'mentioned,followers'));
		self::assertSame(ReplyRule::NOBODY, $this->service->ruleForAuthor('alice', 'bogus'));

		$list = $this->lists->create('alice', 'Close friends');

		self::assertSame(
			'list:' . $list->id,
			$this->service->ruleForAuthor('alice', 'list:' . $list->id),
		);
		// A list that is not the author's own is dropped; with nothing else
		// left the rule fails closed rather than widening to everyone.
		$foreign = $this->lists->create('bob', 'Bobs list');
		self::assertSame(ReplyRule::NOBODY, $this->service->ruleForAuthor('alice', 'list:' . $foreign->id));
		self::assertSame(
			'mentioned',
			$this->service->ruleForAuthor('alice', 'mentioned,list:' . $foreign->id),
		);
	}

	public function testGranteesLeadWithTheAuthorAndNameCollections(): void
	{
		$grantees = $this->service->grantees('alice', 'followers,mentioned', ['https://remote.example/users/carol']);

		self::assertSame($this->activities->actorId('alice'), $grantees[0]);
		self::assertContains($this->activities->followersId('alice'), $grantees);
		self::assertContains('https://remote.example/users/carol', $grantees);
	}

	public function testGranteesResolveListMembersToActorIds(): void
	{
		$list = $this->lists->create('alice', 'Close friends');
		$this->lists->addMembers('alice', $list->id, ['carol']);

		$grantees = $this->service->grantees('alice', 'list:' . $list->id);

		self::assertSame($this->activities->actorId('carol'), $grantees[1]);
	}

	public function testAnUnrestrictedPostAdmitsEveryone(): void
	{
		$post = $this->post('everyone');

		self::assertTrue($this->service->allowsLocalReply($post, 'bob'));
		self::assertTrue($this->service->allowsRemoteReply($post, self::BOB));
	}

	public function testNobodyAdmitsOnlyTheAuthor(): void
	{
		$post = $this->post('nobody');

		self::assertTrue($this->service->allowsLocalReply($post, 'alice'));
		self::assertFalse($this->service->allowsLocalReply($post, 'bob'));
		self::assertFalse($this->service->allowsRemoteReply($post, self::BOB));
	}

	public function testFollowersAdmitsLocalAndRemoteFollowers(): void
	{
		$post = $this->post('followers');

		// bob follows alice locally; carol does not.
		$this->followerEdges->insert(new Follower(
			id: 'f-bob',
			localUserId: 'alice',
			actorId: $this->activities->actorId('bob'),
			inboxUrl: 'https://social.example/@bob/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
			local: true,
		));
		// A remote follower of alice's local account.
		$this->followerEdges->insert(new Follower(
			id: 'f-remote',
			localUserId: 'alice',
			actorId: self::BOB,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));

		self::assertTrue($this->service->allowsLocalReply($post, 'bob'));
		self::assertFalse($this->service->allowsLocalReply($post, 'carol'));
		self::assertTrue($this->service->allowsRemoteReply($post, self::BOB));
		self::assertFalse($this->service->allowsRemoteReply($post, 'https://remote.example/users/eve'));
	}

	public function testFollowingAdmitsWhoTheAuthorFollows(): void
	{
		$post = $this->post('following');

		// alice follows bob locally and carol on the remote instance.
		$this->followerEdges->insert(new Follower(
			id: 'f-alice-bob',
			localUserId: 'bob',
			actorId: $this->activities->actorId('alice'),
			inboxUrl: 'https://social.example/@alice/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
			local: true,
		));
		$this->followingEdges->insert(new FollowedActor(
			id: 'fw-1',
			localUserId: 'alice',
			actorId: self::BOB,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
			state: FollowState::Accepted,
		));

		self::assertTrue($this->service->allowsLocalReply($post, 'bob'));
		self::assertFalse($this->service->allowsLocalReply($post, 'carol'));
		self::assertTrue($this->service->allowsRemoteReply($post, self::BOB));
	}

	public function testMentionedAdmitsTheMentionedActors(): void
	{
		$post = $this->post('mentioned', [$this->activities->actorId('carol'), self::BOB]);

		self::assertTrue($this->service->allowsLocalReply($post, 'carol'));
		self::assertFalse($this->service->allowsLocalReply($post, 'dave'));
		self::assertTrue($this->service->allowsRemoteReply($post, self::BOB));
		self::assertFalse($this->service->allowsRemoteReply($post, 'https://remote.example/users/eve'));
	}

	public function testAListAdmitsItsMembers(): void
	{
		$list = $this->lists->create('alice', 'Close friends');
		$this->lists->addMembers('alice', $list->id, ['carol']);

		$post = $this->post('list:' . $list->id);

		self::assertTrue($this->service->allowsLocalReply($post, 'carol'));
		self::assertFalse($this->service->allowsLocalReply($post, 'dave'));
	}

	public function testARemoteParentWithoutAPolicyStaysReplyable(): void
	{
		self::assertTrue($this->service->allowsRemoteParentReply($this->remoteParent(null), 'bob'));
	}

	public function testARemoteParentPolicyThatGrantsNothingDeniesEveryone(): void
	{
		$parent = $this->remoteParent(new RemoteReplyPolicy());

		self::assertFalse($this->service->allowsRemoteParentReply($parent, 'bob'));
		// The remote author may still reply through their own actor entry.
		self::assertFalse(
			$this->service->allowsRemoteParentReply(
				$this->remoteParent(new RemoteReplyPolicy(automaticApproval: [])),
				'bob',
			),
		);
	}

	public function testARemoteParentPolicyHonoursAutomaticApproval(): void
	{
		$public = $this->remoteParent(new RemoteReplyPolicy(
			automaticApproval: [ActivityFactory::PUBLIC_COLLECTION],
		));
		self::assertTrue($this->service->allowsRemoteParentReply($public, 'bob'));

		$authorOnly = $this->remoteParent(new RemoteReplyPolicy(
			automaticApproval: ['https://remote.example/users/alice'],
		));
		// The entry names the post author: bob is not them.
		self::assertFalse($this->service->allowsRemoteParentReply($authorOnly, 'bob'));

		$bobOnly = $this->remoteParent(new RemoteReplyPolicy(
			automaticApproval: [$this->activities->actorId('bob')],
		));
		self::assertTrue($this->service->allowsRemoteParentReply($bobOnly, 'bob'));
		self::assertFalse($this->service->allowsRemoteParentReply($bobOnly, 'carol'));
	}

	public function testARemoteParentPolicyHonoursFollowersAndFollowingCollections(): void
	{
		// alice's followers collection admits bob once bob follows the remote author.
		$this->followingEdges->insert(new FollowedActor(
			id: 'fw-follower',
			localUserId: 'bob',
			actorId: 'https://remote.example/users/alice',
			inboxUrl: 'https://remote.example/users/alice/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
			state: FollowState::Accepted,
		));
		$followers = $this->remoteParent(new RemoteReplyPolicy(
			automaticApproval: ['https://remote.example/users/alice/followers'],
		));
		self::assertTrue($this->service->allowsRemoteParentReply($followers, 'bob'));
		self::assertFalse($this->service->allowsRemoteParentReply($followers, 'carol'));

		// alice's following collection admits bob once the remote author
		// follows bob back.
		$this->followerEdges->insert(new Follower(
			id: 'f-back',
			localUserId: 'bob',
			actorId: 'https://remote.example/users/alice',
			inboxUrl: 'https://remote.example/users/alice/inbox',
			followedAt: Time::parse('2026-11-11T09:00:00Z'),
		));
		$following = $this->remoteParent(new RemoteReplyPolicy(
			automaticApproval: ['https://remote.example/users/alice/following'],
		));
		self::assertTrue($this->service->allowsRemoteParentReply($following, 'bob'));
		self::assertFalse($this->service->allowsRemoteParentReply($following, 'carol'));
	}

	public function testManualApprovalAloneGrantsNothing(): void
	{
		$parent = $this->remoteParent(new RemoteReplyPolicy(
			manualApproval: [$this->activities->actorId('bob')],
		));

		self::assertFalse($this->service->allowsRemoteParentReply($parent, 'bob'));
	}

	private function post(string $rule, array $mentionActorIds = []): Post
	{
		return new Post(
			id: 'p1',
			authorId: 'alice',
			content: 'hello',
			visibility: Visibility::Public,
			publishedAt: Time::parse('2026-11-11T10:00:00Z'),
			replyRule: $rule,
			replyGrantees: [$this->activities->actorId('alice')],
			mentionActorIds: $mentionActorIds,
		);
	}

	private function remoteParent(?RemoteReplyPolicy $policy): RemotePost
	{
		return new RemotePost(
			activityId: 'https://remote.example/activities/1',
			objectId: 'https://remote.example/notes/1',
			actorId: 'https://remote.example/users/alice',
			kind: RemotePostKind::Post,
			content: 'remote hello',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			objectAuthorId: 'https://remote.example/users/alice',
			replyPolicy: $policy,
		);
	}
}
