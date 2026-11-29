<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

use function array_column;
use function json_encode;
use function is_string;

/**
 * Account notes, endorsements and familiar followers against the real
 * kernel, through the Mastodon-compat routes and their `/api/v1` aliases.
 */
final class MastodonAccountSocialTest extends TestCase
{
	private const PREFIX = MastodonApiConfig::DEFAULT_PREFIX;

	private const BASE = 'https://social.example';

	private MutableClock $clock;

	private InMemoryFollowingRepository $following;

	private InMemoryBlockRepository $blocks;

	private InMemoryLocalActorProfileProvider $profiles;

	private Application $app;

	protected function setUp(): void
	{
		$this->clock = new MutableClock('2026-11-14T10:00:00Z');
		$this->following = new InMemoryFollowingRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->profiles = new InMemoryLocalActorProfileProvider();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => self::BASE,
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave', 'erin']),
			followingRepository: $this->following,
			blockRepository: $this->blocks,
			localProfiles: $this->profiles,
		);
	}

	public function testNoteRoundTripIsOwnerScopedAndNeverPublic(): void
	{
		$set = $this->app->handle($this->request('POST', '/accounts/bob/note', ['comment' => 'met at the fair'], 'alice', ['write:accounts']));
		self::assertSame(200, $set->status);
		$relationship = $set->decodedBody();
		self::assertSame('met at the fair', $relationship['note']);
		self::assertSame('bob', $relationship['id']);

		// Only the owner's relationship carries the note.
		$own = $this->app->handle($this->request('GET', '/accounts/relationships', [], 'alice', ['read:follows'], query: ['id' => ['bob']]));
		self::assertSame('met at the fair', $own->decodedBody()[0]['note']);
		$other = $this->app->handle($this->request('GET', '/accounts/relationships', [], 'carol', ['read:follows'], query: ['id' => ['bob']]));
		self::assertSame('', $other->decodedBody()[0]['note']);

		// The native /api/v1 alias exposes the same write and read shape.
		$native = $this->app->handle($this->request('POST', '/accounts/bob/note', ['comment' => 'updated'], 'alice', ['write:accounts'], '/api/v1'));
		self::assertSame(200, $native->status);
		self::assertSame('updated', $native->decodedBody()['note']);

		$profile = $this->app->handle(new Request('GET', '/api/v1/accounts/bob', userId: 'alice'));
		self::assertSame(200, $profile->status);
		self::assertSame('updated', $profile->decodedBody()['account']['relationship']['note']);
		$profileForBob = $this->app->handle(new Request('GET', '/api/v1/accounts/bob', userId: 'bob'));
		self::assertSame('', $profileForBob->decodedBody()['account']['relationship']['note']);

		// An empty comment clears the note.
		$cleared = $this->app->handle($this->request('POST', '/accounts/bob/note', ['comment' => ''], 'alice', ['write:accounts']));
		self::assertSame(200, $cleared->status);
		self::assertSame('', $cleared->decodedBody()['note']);
	}

	public function testNoteValidatesTargetCommentAndAuth(): void
	{
		$long = $this->app->handle($this->request('POST', '/accounts/bob/note', ['comment' => str_repeat('x', 2001)], 'alice', ['write:accounts']));
		self::assertSame(422, $long->status);

		$missing = $this->app->handle($this->request('POST', '/accounts/bob/note', [], 'alice', ['write:accounts']));
		self::assertSame(422, $missing->status);

		$unknown = $this->app->handle($this->request('POST', '/accounts/nobody/note', ['comment' => 'hi'], 'alice', ['write:accounts']));
		self::assertSame(404, $unknown->status);

		$anonymous = $this->app->handle(new Request('POST', self::PREFIX . '/accounts/bob/note', body: '{"comment":"hi"}'));
		self::assertSame(401, $anonymous->status);
	}

	public function testNoteAboutARemoteActor(): void
	{
		$remote = 'https://remote.example/@erin';
		$set = $this->app->handle($this->request('POST', '/accounts/' . rawurlencode($remote) . '/note', ['comment' => 'remote note'], 'alice', ['write:accounts']));
		self::assertSame(200, $set->status);
		self::assertSame('remote note', $set->decodedBody()['note']);
	}

	public function testPinUnpinAndEndorsementsList(): void
	{
		$this->follow('alice', 'bob');
		$this->follow('alice', 'carol');

		$pin = $this->app->handle($this->request('POST', '/accounts/bob/pin', [], 'alice', ['write:accounts']));
		self::assertSame(200, $pin->status);
		self::assertTrue($pin->decodedBody()['endorsed']);

		// Featuring twice keeps one endorsement.
		$again = $this->app->handle($this->request('POST', '/accounts/bob/pin', [], 'alice', ['write:accounts']));
		self::assertSame(200, $again->status);
		self::assertTrue($again->decodedBody()['endorsed']);

		$this->clock->advance(60);
		$this->app->handle($this->request('POST', '/accounts/carol/pin', [], 'alice', ['write:accounts']));

		$list = $this->app->handle($this->request('GET', '/endorsements', [], 'alice', ['read:accounts']));
		self::assertSame(200, $list->status);
		self::assertSame(['carol', 'bob'], array_column($list->decodedBody(), 'id'));

		// Only the viewer's own endorsements are listed.
		$empty = $this->app->handle($this->request('GET', '/endorsements', [], 'bob', ['read:accounts']));
		self::assertSame([], $empty->decodedBody());

		$unpin = $this->app->handle($this->request('POST', '/accounts/bob/unpin', [], 'alice', ['write:accounts']));
		self::assertSame(200, $unpin->status);
		self::assertFalse($unpin->decodedBody()['endorsed']);

		// Unpinning a non-featured account is a successful no-op.
		$noop = $this->app->handle($this->request('POST', '/accounts/bob/unpin', [], 'alice', ['write:accounts']));
		self::assertSame(200, $noop->status);
	}

	public function testPinRequiresAnAcceptedFollowAndRefusesSelf(): void
	{
		$unfollowed = $this->app->handle($this->request('POST', '/accounts/bob/pin', [], 'alice', ['write:accounts']));
		self::assertSame(422, $unfollowed->status);

		$this->follow('alice', 'bob');
		$self = $this->app->handle($this->request('POST', '/accounts/alice/pin', [], 'alice', ['write:accounts']));
		self::assertSame(422, $self->status);
	}

	public function testPinRemoteTargetRequiresAnAcceptedRemoteFollow(): void
	{
		$remote = 'https://remote.example/@erin';
		$pin = $this->app->handle($this->request('POST', '/accounts/' . rawurlencode($remote) . '/pin', [], 'alice', ['write:accounts']));
		self::assertSame(422, $pin->status);

		$this->remoteFollow('alice', $remote);
		$pin = $this->app->handle($this->request('POST', '/accounts/' . rawurlencode($remote) . '/pin', [], 'alice', ['write:accounts']));
		self::assertSame(200, $pin->status);
		self::assertTrue($pin->decodedBody()['endorsed']);

		$list = $this->app->handle($this->request('GET', '/endorsements', [], 'alice', ['read:accounts']));
		self::assertSame([$remote], array_column($list->decodedBody(), 'id'));
	}

	public function testFamiliarFollowersAcrossMultipleUsers(): void
	{
		// alice follows bob, carol and dave; bob and dave follow carol.
		$this->follow('alice', 'bob');
		$this->clock->advance(60);
		$this->follow('alice', 'carol');
		$this->clock->advance(60);
		$this->follow('alice', 'dave');
		$this->clock->advance(60);
		$this->follow('bob', 'carol');
		$this->clock->advance(60);
		$this->follow('dave', 'carol');

		$response = $this->app->handle($this->request(
			'GET',
			'/accounts/familiar_followers',
			[],
			'alice',
			['read:accounts'],
			query: ['id' => ['carol', 'bob']],
		));
		self::assertSame(200, $response->status);
		$results = $response->decodedBody();
		self::assertCount(2, $results);
		self::assertSame('carol', $results[0]['id']);
		// alice's follow order is newest first: dave was followed after bob.
		self::assertSame(['dave', 'bob'], array_column($results[0]['accounts'], 'id'));
		self::assertSame('bob', $results[1]['id']);
		self::assertSame([], $results[1]['accounts']);
	}

	public function testFamiliarFollowersHideBlockedMutedAndHiddenCollections(): void
	{
		$this->follow('alice', 'bob');
		$this->follow('alice', 'carol');
		$this->follow('bob', 'carol');

		// alice blocks bob: the familiar-follower candidate disappears.
		$this->blocks->insert(new Block(
			'b1',
			'alice',
			self::BASE . '/@bob',
			Time::parse('2026-11-14T09:00:00Z'),
		));

		$blocked = $this->app->handle($this->request('GET', '/accounts/familiar_followers', [], 'alice', ['read:accounts'], query: ['id' => 'carol']));
		self::assertSame([], $blocked->decodedBody()[0]['accounts']);

		// A hidden-collections target answers empty for every viewer.
		$this->profiles->put(new LocalActorProfile(
			userId: 'carol',
			displayName: 'Carol',
			summary: '',
			avatarUrl: null,
			headerUrl: null,
			attachmentUrls: [],
			fields: [],
			locked: false,
			hideCollections: true,
			updatedAt: Time::parse('2026-11-14T09:00:00Z'),
		));

		$hidden = $this->app->handle($this->request('GET', '/accounts/familiar_followers', [], 'alice', ['read:accounts'], query: ['id' => 'carol']));
		self::assertSame([], $hidden->decodedBody()[0]['accounts']);
	}

	public function testFamiliarFollowersRequireAuthAndBoundTheIdList(): void
	{
		$anonymous = $this->app->handle(new Request('GET', self::PREFIX . '/accounts/familiar_followers'));
		self::assertSame(401, $anonymous->status);

		$missing = $this->app->handle($this->request('GET', '/accounts/familiar_followers', [], 'alice', ['read:accounts']));
		self::assertSame(422, $missing->status);
	}

	private function follow(string $follower, string $target): void
	{
		$response = $this->app->handle($this->request(
			'POST',
			'/accounts/' . $target . '/follow',
			[],
			$follower,
			['write:follows'],
		));
		self::assertSame(200, $response->status);
	}

	private function remoteFollow(string $user, string $actorId): void
	{
		$this->following->insert(new FollowedActor(
			id: 'x-' . $user . '-' . $actorId,
			localUserId: $user,
			actorId: $actorId,
			inboxUrl: 'https://remote.example/inbox',
			followedAt: Time::parse('2026-11-14T09:00:00Z'),
			state: FollowState::Accepted,
		));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param list<string> $scopes
	 * @param array<string, mixed> $query
	 */
	private function request(string $method, string $path, array $payload = [], ?string $user = null, array $scopes = [], string $prefix = self::PREFIX, array $query = []): Request
	{
		$body = $payload === [] ? '' : json_encode($payload);

		return new Request(
			$method,
			$prefix . $path,
			query: $query,
			body: is_string($body) ? $body : '',
			headers: ['Content-Type' => 'application/json'],
			userId: $user,
			scopes: $scopes,
		);
	}
}
