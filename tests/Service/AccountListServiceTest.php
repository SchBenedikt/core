<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Timeline\AccountListMemberNotEligibleException;
use AlohaSocial\Core\Domain\Timeline\AccountListNotFoundException;
use AlohaSocial\Core\Domain\Timeline\InMemoryAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\ListRepliesPolicy;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

final class AccountListServiceTest extends TestCase
{
	private const REMOTE_ACTOR = 'https://remote.example/users/carol';

	private const REMOTE_DID = 'did:plc:carol';

	private FrozenClock $clock;

	private AccountListService $lists;

	private InMemoryFollowingRepository $following;

	private InMemoryAtprotoFollowRepository $atprotoFollows;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-13T12:00:00Z'));
		$this->lists = new AccountListService(
			new InMemoryAccountListRepository(),
			$this->clock,
			new SequenceIdGenerator(),
		);
		$this->following = new InMemoryFollowingRepository();
		$this->atprotoFollows = new InMemoryAtprotoFollowRepository();
	}

	public function testCreateUsesDefaultsAndTrimsTheTitle(): void
	{
		$list = $this->lists->create('alice', '  Friends  ');

		self::assertSame('list-id-1', $list->id);
		self::assertSame('Friends', $list->title);
		self::assertSame(ListRepliesPolicy::Followed, $list->repliesPolicy);
		self::assertFalse($list->exclusive);
		self::assertSame('2026-11-13T12:00:00Z', $list->createdAt->format('Y-m-d\TH:i:s\Z'));
		self::assertSame($list->createdAt, $list->updatedAt);
		self::assertSame([$list], $this->lists->lists('alice'));
	}

	public function testCreateAcceptsAPolicyAndTheExclusiveFlag(): void
	{
		$list = $this->lists->create('alice', 'Quiet', 'none', true);

		self::assertSame(ListRepliesPolicy::None, $list->repliesPolicy);
		self::assertTrue($list->exclusive);
		self::assertSame($list->id, $this->lists->find('alice', $list->id)->id);
	}

	public function testUpdateIsPartialAndScopedToTheOwner(): void
	{
		$list = $this->lists->create('alice', 'Friends');
		$this->clock->advance(5);
		$updated = $this->lists->update(
			'alice',
			$list->id,
			'Close friends',
			'list',
			true,
		);

		self::assertSame('Close friends', $updated->title);
		self::assertSame(ListRepliesPolicy::Members, $updated->repliesPolicy);
		self::assertTrue($updated->exclusive);
		self::assertSame($list->createdAt, $updated->createdAt);
		self::assertSame('2026-11-13T12:00:05Z', $updated->updatedAt->format('Y-m-d\TH:i:s\Z'));

		self::assertSame(
			$updated,
			$this->lists->update('alice', $list->id),
		);

		$this->expectException(AccountListNotFoundException::class);
		$this->lists->update('bob', $list->id, 'Stolen');
	}

	public function testAnEmptyOrInvalidTitleAndPolicyAreRejected(): void
	{
		foreach ([null, '', '   '] as $title) {
			try {
				$this->lists->create('alice', $title);
				self::fail('Expected the title to be rejected.');
			} catch (ValidationException $exception) {
				self::assertArrayHasKey('title', $exception->fields());
			}
		}

		$this->expectException(ValidationException::class);
		$this->lists->create('alice', 'Friends', 'everyone');
	}

	public function testMembershipIsDeduplicatedAndIdempotent(): void
	{
		$list = $this->lists->create('alice', 'Friends');
		$this->lists->addMembers('alice', $list->id, ['bob', 'bob', 'carol']);

		self::assertSame(['carol', 'bob'], $this->lists->memberIds('alice', $list->id));

		$this->clock->advance(1);
		$this->lists->addMembers('alice', $list->id, ['bob']);
		self::assertSame(['carol', 'bob'], $this->lists->memberIds('alice', $list->id));

		$this->lists->removeMembers('alice', $list->id, ['bob', 'mallory']);
		self::assertSame(['carol'], $this->lists->memberIds('alice', $list->id));
	}

	public function testMembershipCommandsRejectEmptyOrOversizedInput(): void
	{
		$list = $this->lists->create('alice', 'Friends');

		try {
			$this->lists->addMembers('alice', $list->id, []);
			self::fail('Expected an empty membership list to be rejected.');
		} catch (ValidationException $exception) {
			self::assertArrayHasKey('account_ids', $exception->fields());
		}

		$ids = [];
		for ($index = 0; $index <= AccountListService::MAX_ACCOUNTS_PER_REQUEST; $index++) {
			$ids[] = 'account-' . $index;
		}

		$this->expectException(ValidationException::class);
		$this->lists->addMembers('alice', $list->id, $ids);
	}

	public function testDuplicateMembershipIdsStillCountTowardsTheRequestLimit(): void
	{
		$list = $this->lists->create('alice', 'Friends');

		$this->expectException(ValidationException::class);
		$this->lists->addMembers(
			'alice',
			$list->id,
			array_fill(0, AccountListService::MAX_ACCOUNTS_PER_REQUEST + 1, 'bob'),
		);
	}

	public function testForeignMembershipReadsAndDeletesAreNotFound(): void
	{
		$list = $this->lists->create('alice', 'Friends');
		$this->lists->addMembers('alice', $list->id, ['bob']);

		$this->expectException(AccountListNotFoundException::class);
		$this->lists->memberIds('bob', $list->id);
	}

	public function testExclusiveActorIdsComeOnlyFromExclusiveLists(): void
	{
		$normal = $this->lists->create('alice', 'Normal');
		$exclusive = $this->lists->create('alice', 'Exclusive', 'followed', true);
		$this->lists->addMembers('alice', $normal->id, ['bob']);
		$this->lists->addMembers('alice', $exclusive->id, ['carol']);

		self::assertSame(['carol'], $this->lists->exclusiveActorIds('alice'));
	}

	public function testDeleteIsScopedAndRemovesTheList(): void
	{
		$list = $this->lists->create('alice', 'Friends');

		try {
			$this->lists->delete('bob', $list->id);
			self::fail('Expected a foreign delete to be rejected.');
		} catch (AccountListNotFoundException) {
			self::assertSame($list->id, $this->lists->find('alice', $list->id)->id);
		}

		$this->lists->delete('alice', $list->id);

		$this->expectException(AccountListNotFoundException::class);
		$this->lists->find('alice', $list->id);
	}

	public function testRemoteMembersRequireAnExistingFollowAndWriteNothingOtherwise(): void
	{
		$lists = $this->guardedLists();
		$list = $lists->create('alice', 'Friends');

		try {
			$lists->addMembers('alice', $list->id, ['bob', self::REMOTE_ACTOR]);
			self::fail('Expected an unfollowed remote actor to be rejected.');
		} catch (AccountListMemberNotEligibleException) {
		}

		self::assertSame([], $lists->memberIds('alice', $list->id));
	}

	public function testPendingAndAcceptedActivityPubFollowsMakeARemoteActorEligible(): void
	{
		$lists = $this->guardedLists();
		$list = $lists->create('alice', 'Friends');

		$this->follow('alice', self::REMOTE_ACTOR, FollowState::Pending);
		$lists->addMembers('alice', $list->id, [self::REMOTE_ACTOR]);
		self::assertSame([self::REMOTE_ACTOR], $lists->memberIds('alice', $list->id));

		$this->follow('alice', 'https://remote.example/users/dave', FollowState::Rejected);
		try {
			$lists->addMembers('alice', $list->id, ['https://remote.example/users/dave']);
			self::fail('Expected a rejected follow not to qualify.');
		} catch (AccountListMemberNotEligibleException) {
		}
	}

	public function testAtprotoIdentitiesJoinThroughTheirOwnFollowGraph(): void
	{
		$lists = $this->guardedLists();
		$list = $lists->create('alice', 'Friends');

		try {
			$lists->addMembers('alice', $list->id, [self::REMOTE_DID]);
			self::fail('Expected an unfollowed AT identity to be rejected.');
		} catch (AccountListMemberNotEligibleException) {
		}

		$this->atprotoFollows->save(new AtprotoFollow(
			'alice', 'did:plc:alice', self::REMOTE_DID, '3jzfcijpj2z2a', null, null,
			AtprotoFollow::PENDING, Time::parse('2026-11-13T11:00:00Z'),
		));
		$lists->addMembers('alice', $list->id, [self::REMOTE_DID]);
		self::assertSame([self::REMOTE_DID], $lists->memberIds('alice', $list->id));
	}

	public function testRemovingARemoteMemberNeedsNoFollow(): void
	{
		$lists = $this->guardedLists();
		$list = $lists->create('alice', 'Friends');
		$this->follow('alice', self::REMOTE_ACTOR, FollowState::Accepted);
		$lists->addMembers('alice', $list->id, [self::REMOTE_ACTOR]);

		$this->following->remove('alice', self::REMOTE_ACTOR);
		$lists->removeMembers('alice', $list->id, [self::REMOTE_ACTOR]);

		self::assertSame([], $lists->memberIds('alice', $list->id));
	}

	public function testUnknownNonRemoteIdsAreNotEligibleMembers(): void
	{
		$lists = $this->guardedLists();
		$list = $lists->create('alice', 'Friends');

		$this->expectException(AccountListMemberNotEligibleException::class);
		$lists->addMembers('alice', $list->id, ['mallory']);
	}

	private function guardedLists(): AccountListService
	{
		return new AccountListService(
			new InMemoryAccountListRepository(),
			$this->clock,
			new SequenceIdGenerator(),
			new InMemoryActorDirectory(['alice', 'bob']),
			$this->following,
			$this->atprotoFollows,
		);
	}

	private function follow(string $localUserId, string $actorId, FollowState $state): void
	{
		$this->following->insert(new FollowedActor(
			'id-' . $actorId,
			$localUserId,
			$actorId,
			'https://remote.example/inbox',
			Time::parse('2026-11-13T10:00:00Z'),
			$state,
		));
	}
}
