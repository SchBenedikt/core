<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemotePoll;
use AlohaSocial\Core\Domain\Federation\RemotePollOption;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Search\RemoteActorProfile;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\MastodonClient;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_merge;
use function json_encode;
use function rawurlencode;
use function sort;

/**
 * Mastodon-client conformance coverage for the compatibility surface.
 *
 * `MastodonClient` replays the documented REST call patterns of the official
 * Mastodon web app and mobile clients — bootstrap, compose, timeline paging,
 * status actions, the social graph, polls, lists, filters and notification
 * polling — against the real HTTP kernel. The assertions pin the wire-level
 * contract a client depends on: entity shapes, `Link` pagination headers,
 * idempotent writes, scope enforcement and the stable error envelope.
 *
 * This is a deterministic simulation of client call order, not a run of a
 * real Mastodon client binary; a live-client smoke test against a deployed
 * host remains external to the core.
 */
final class MastodonClientConformanceTest extends TestCase
{
	private const READ_ALL = [
		'read:accounts',
		'read:statuses',
		'read:follows',
		'read:notifications',
		'read:search',
		'read:lists',
		'read:filters',
		'read:bookmarks',
		'read:mutes',
		'read:blocks',
		'read:conversations',
	];

	private const WRITE_ALL = [
		'write:statuses',
		'write:favourites',
		'write:accounts',
		'write:follows',
		'write:notifications',
		'write:lists',
		'write:filters',
		'write:bookmarks',
		'write:mutes',
		'write:blocks',
		'write:conversations',
		'write:media',
	];

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testBootstrapVerifiesInstanceAndCredentialsShapes(): void
	{
		$app = $this->app();
		$anonymous = new MastodonClient($app);

		// The official client fetches instance metadata before anything else.
		$instance = $anonymous->instance();
		self::assertSame(200, $instance->status, json_encode($instance->decodedBody()));
		$body = $instance->decodedBody();
		self::assertIsArray($body);
		foreach (['uri', 'title', 'short_description', 'description', 'version', 'urls', 'stats', 'languages', 'registrations', 'configuration', 'rules'] as $key) {
			self::assertArrayHasKey($key, $body);
		}
		self::assertSame('social.example', $body['uri']);
		self::assertSame('Aloha Social', $body['title']);
		self::assertStringContainsString('compatible', (string) $body['version']);
		foreach (['statuses', 'media_attachments', 'polls', 'accounts'] as $section) {
			self::assertArrayHasKey($section, $body['configuration']);
		}
		self::assertSame('', $body['urls']['streaming_api']);

		// verify_credentials is the first authenticated call a client makes.
		$unauthenticated = $anonymous->verifyCredentials();
		self::assertSame(401, $unauthenticated->status);
		self::assertSame('authentication_required', $unauthenticated->decodedBody()['error']['code']);
		self::assertSame('Bearer', $unauthenticated->header('WWW-Authenticate'));

		$alice = new MastodonClient($app, 'alice', self::READ_ALL);
		$credentials = $alice->verifyCredentials();
		self::assertSame(200, $credentials->status, json_encode($credentials->decodedBody()));
		$account = $credentials->decodedBody();
		self::assertIsArray($account);
		foreach ([
			'id', 'username', 'acct', 'display_name', 'locked', 'bot', 'created_at',
			'note', 'url', 'avatar', 'header', 'followers_count', 'following_count',
			'statuses_count', 'emojis', 'fields',
		] as $key) {
			self::assertArrayHasKey($key, $account);
		}
		self::assertSame('alice', $account['username']);
		self::assertSame('alice', $account['acct']);

		// A token without the route's scope is refused with a stable code.
		$wrongScope = new MastodonClient($app, 'alice', ['read:statuses']);
		$denied = $wrongScope->verifyCredentials();
		self::assertSame(403, $denied->status);
		self::assertSame('insufficient_scope', $denied->decodedBody()['error']['code']);
	}

	public function testComposeReadAndPaginatedTimelinesFollowClientOrder(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$bob = new MastodonClient($app, 'bob', self::WRITE_ALL);
		$alice = new MastodonClient($app, 'alice', self::READ_ALL);

		// A client retries a timed-out compose with the same Idempotency-Key.
		$fields = [
			'status' => 'conformance post #hello',
			'visibility' => 'public',
			'language' => 'en',
		];
		$created = $bob->createStatus($fields, 'compose-key-1');
		self::assertSame(200, $created->status, json_encode($created->decodedBody()));
		$status = $created->decodedBody();
		self::assertIsArray($status);
		self::assertNotSame('', (string) $status['id']);
		foreach ([
			'id', 'created_at', 'in_reply_to_id', 'in_reply_to_account_id',
			'sensitive', 'spoiler_text', 'visibility', 'language', 'uri', 'url',
			'replies_count', 'reblogs_count', 'favourites_count', 'edited_at',
			'content', 'account', 'media_attachments', 'mentions', 'tags',
			'emojis', 'card', 'poll', 'quote', 'favourited', 'reblogged',
			'muted', 'bookmarked', 'pinned',
		] as $key) {
			self::assertArrayHasKey($key, $status);
		}
		self::assertSame('public', $status['visibility']);
		self::assertSame('bob', $status['account']['username']);
		self::assertSame(0, $status['favourites_count']);
		self::assertFalse($status['favourited']);
		self::assertContains('hello', array_column($status['tags'], 'name'));

		$retry = $bob->createStatus($fields, 'compose-key-1');
		self::assertSame(200, $retry->status);
		self::assertSame($status['id'], $retry->decodedBody()['id']);

		$conflict = $bob->createStatus(['status' => 'different'], 'compose-key-1');
		self::assertSame(409, $conflict->status);
		self::assertSame('idempotency_conflict', $conflict->decodedBody()['error']['code']);

		// The status is then readable by id, anonymously and with context.
		$show = (new MastodonClient($app))->status((string) $status['id']);
		self::assertSame(200, $show->status);
		self::assertSame($status['id'], $show->decodedBody()['id']);

		$context = (new MastodonClient($app))->statusContext((string) $status['id']);
		self::assertSame(200, $context->status);
		self::assertSame([], $context->decodedBody()['ancestors']);
		self::assertIsArray($context->decodedBody()['descendants']);

		// Two more posts let the client exercise Link-header pagination.
		$this->clock->advance(1);
		$second = $bob->createStatus(['status' => 'second', 'visibility' => 'public'])->decodedBody();
		$this->clock->advance(1);
		$third = $bob->createStatus(['status' => 'third', 'visibility' => 'public'])->decodedBody();

		$page = $alice->publicTimeline(['limit' => '2']);
		self::assertSame(200, $page->status);
		self::assertCount(2, $page->decodedBody());
		self::assertSame([(string) $third['id'], (string) $second['id']], array_column($page->decodedBody(), 'id'));

		$link = (string) $page->header('Link');
		self::assertStringContainsString('rel="next"', $link);
		self::assertStringContainsString('max_id=' . rawurlencode((string) $second['id']), $link);

		$next = $alice->publicTimeline([
			'limit' => '2',
			'max_id' => (string) $second['id'],
		]);
		self::assertSame(200, $next->status);
		$ids = array_column($next->decodedBody(), 'id');
		self::assertContains((string) $status['id'], $ids);
		self::assertNotContains((string) $third['id'], $ids);

		// Editing is a PUT on the same id, like the official client's edit flow.
		$updated = $bob->updateStatus((string) $status['id'], [
			'status' => 'conformance post, edited',
		]);
		self::assertSame(200, $updated->status, json_encode($updated->decodedBody()));
		self::assertStringContainsString('edited', (string) $updated->decodedBody()['content']);
		self::assertNotNull($updated->decodedBody()['edited_at']);

		$deleted = $bob->deleteStatus((string) $second['id']);
		self::assertSame(204, $deleted->status);
		$gone = (new MastodonClient($app))->status((string) $second['id']);
		self::assertSame(404, $gone->status);
		self::assertSame('not_found', $gone->decodedBody()['error']['code']);
	}

	public function testStatusActionsAreIdempotentAndFeedNotifications(): void
	{
		$app = $this->app(actors: ['alice', 'bob']);
		$bob = new MastodonClient($app, 'bob', array_merge(self::READ_ALL, self::WRITE_ALL));
		$alice = new MastodonClient($app, 'alice', array_merge(self::READ_ALL, self::WRITE_ALL));

		// Counters are hidden by default; this flow asserts the real numbers,
		// so alice opts into seeing them.
		$shown = $app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['hide_counts' => false], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(200, $shown->status, $shown->body);

		$status = $bob->createStatus(['status' => 'like me', 'visibility' => 'public'])->decodedBody();
		$id = (string) $status['id'];

		$liked = $alice->favourite($id);
		self::assertSame(200, $liked->status, json_encode($liked->decodedBody()));
		self::assertTrue($liked->decodedBody()['favourited']);
		self::assertSame(1, $liked->decodedBody()['favourites_count']);

		// A retried favourite must not double-count.
		$again = $alice->favourite($id);
		self::assertSame(200, $again->status);
		self::assertSame(1, $again->decodedBody()['favourites_count']);

		// The reblog response is the boost wrapper; the viewer flags live on
		// the original status, which the client refetches.
		$boosted = $alice->reblog($id);
		self::assertSame(200, $boosted->status);
		$boost = $boosted->decodedBody();
		self::assertSame('alice', $boost['account']['id']);
		self::assertSame($id, $boost['reblog']['id']);

		$originalAfterBoost = $alice->status($id);
		self::assertTrue($originalAfterBoost->decodedBody()['reblogged']);
		self::assertSame(1, $originalAfterBoost->decodedBody()['reblogs_count']);

		// The author polls notifications, as a client does without streaming.
		$notifications = $bob->notifications();
		self::assertSame(200, $notifications->status);
		$list = $notifications->decodedBody();
		self::assertIsArray($list);
		$types = array_column($list, 'type');
		sort($types);
		self::assertContains('favourite', $types);
		self::assertContains('reblog', $types);
		foreach ($list as $notification) {
			self::assertArrayHasKey('id', $notification);
			self::assertArrayHasKey('created_at', $notification);
			self::assertArrayHasKey('account', $notification);
			self::assertArrayHasKey('status', $notification);
			self::assertArrayHasKey('unread', $notification);
		}

		$unread = $bob->unreadNotificationCount();
		self::assertSame(200, $unread->status);
		self::assertGreaterThanOrEqual(2, (int) $unread->decodedBody()['count']);

		$first = $list[0];
		$dismissed = $bob->dismissNotification((string) $first['id']);
		self::assertSame(200, $dismissed->status);
		$after = $bob->notifications();
		self::assertNotContains((string) $first['id'], array_column($after->decodedBody(), 'id'));

		$unfavourited = $alice->unfavourite($id);
		self::assertSame(200, $unfavourited->status);
		self::assertFalse($unfavourited->decodedBody()['favourited']);
		self::assertSame(0, $unfavourited->decodedBody()['favourites_count']);

		$unboosted = $alice->unreblog($id);
		self::assertSame(200, $unboosted->status);
		self::assertFalse($unboosted->decodedBody()['reblogged']);
		self::assertSame(0, $unboosted->decodedBody()['reblogs_count']);
	}

	public function testSocialGraphLookupSearchAndCollectionsFlow(): void
	{
		$app = $this->app(actors: ['alice', 'bob', 'carol']);
		$alice = new MastodonClient($app, 'alice', array_merge(self::READ_ALL, self::WRITE_ALL));
		$bob = new MastodonClient($app, 'bob', self::WRITE_ALL);

		$bob->createStatus(['status' => 'bob public note', 'visibility' => 'public']);

		// Follow, then read the relationship back the way the client does.
		$followed = $alice->follow('bob');
		self::assertSame(200, $followed->status, json_encode($followed->decodedBody()));
		$relationship = $followed->decodedBody();
		foreach (['id', 'following', 'followed_by', 'blocking', 'blocked_by', 'muting', 'requested', 'showing_reblogs'] as $key) {
			self::assertArrayHasKey($key, $relationship);
		}
		self::assertTrue($relationship['following']);
		self::assertFalse($relationship['requested']);

		$repeat = $alice->follow('bob');
		self::assertSame(200, $repeat->status);
		self::assertTrue($repeat->decodedBody()['following']);

		$relationships = $alice->relationships(['bob', 'carol']);
		self::assertSame(200, $relationships->status);
		$byId = [];
		foreach ($relationships->decodedBody() as $entry) {
			$byId[$entry['id']] = $entry;
		}
		self::assertTrue($byId['bob']['following']);
		self::assertFalse($byId['carol']['following']);

		// Account lookup by acct handle and search are the client's discovery calls.
		$lookup = $alice->lookup('bob');
		self::assertSame(200, $lookup->status);
		self::assertSame('bob', $lookup->decodedBody()['username']);

		$lookupMissing = $alice->lookup('nobody');
		self::assertSame(404, $lookupMissing->status);

		$search = $alice->search(['q' => 'bob', 'type' => 'accounts', 'resolve' => 'true']);
		self::assertSame(200, $search->status);
		$accounts = $search->decodedBody()['accounts'];
		self::assertIsArray($accounts);
		self::assertContains('bob', array_column($accounts, 'username'));

		$statusSearch = $alice->search(['q' => 'bob public', 'type' => 'statuses']);
		self::assertSame(200, $statusSearch->status);
		self::assertNotEmpty($statusSearch->decodedBody()['statuses']);

		// Account timelines and collections.
		$statuses = $alice->accountStatuses('bob');
		self::assertSame(200, $statuses->status);
		self::assertNotEmpty($statuses->decodedBody());
		self::assertSame('bob', $statuses->decodedBody()[0]['account']['username']);

		$followers = $alice->accountFollowers('bob');
		self::assertSame(200, $followers->status);
		self::assertContains('alice', array_column($followers->decodedBody(), 'username'));

		$following = $alice->accountFollowing('alice');
		self::assertSame(200, $following->status);
		self::assertContains('bob', array_column($following->decodedBody(), 'username'));

		$account = $alice->account('bob');
		self::assertSame(200, $account->status);
		self::assertSame(1, $account->decodedBody()['followers_count']);

		// Lists: create, add member, read the list timeline, remove, delete.
		$list = $alice->createList(['title' => 'close friends']);
		self::assertSame(200, $list->status, json_encode($list->decodedBody()));
		$listId = (string) $list->decodedBody()['id'];

		$added = $alice->addListAccounts($listId, ['bob']);
		self::assertSame(200, $added->status);

		$listAccounts = $alice->listAccounts($listId);
		self::assertContains('bob', array_column($listAccounts->decodedBody(), 'username'));

		$timeline = $alice->listTimeline($listId);
		self::assertSame(200, $timeline->status);
		self::assertNotEmpty($timeline->decodedBody());

		$removed = $alice->removeListAccounts($listId, ['bob']);
		self::assertSame(200, $removed->status);
		self::assertEmpty($alice->listAccounts($listId)->decodedBody());

		$deleted = $alice->deleteList($listId);
		self::assertSame(200, $deleted->status);

		// Filters use the Mastodon v2 rule shape.
		$filter = $alice->createFilter([
			'title' => 'hide spoilers',
			'context' => ['home', 'notifications'],
			'filter_action' => 'hide',
			'keywords_attributes' => [['keyword' => 'spoiler']],
		]);
		self::assertSame(200, $filter->status, json_encode($filter->decodedBody()));
		$filterId = (string) $filter->decodedBody()['id'];

		$filters = $alice->filters();
		self::assertSame(200, $filters->status);
		self::assertContains($filterId, array_column($filters->decodedBody(), 'id'));

		$filterDeleted = $alice->deleteFilter($filterId);
		self::assertSame(200, $filterDeleted->status);
		self::assertEmpty($alice->filters()->decodedBody());

		// Unfollow returns the relationship to its resting state.
		$unfollowed = $alice->unfollow('bob');
		self::assertSame(200, $unfollowed->status);
		self::assertFalse($unfollowed->decodedBody()['following']);
	}

	public function testRemoteActorFollowLookupAndPollVoteFlow(): void
	{
		$actorId = 'https://remote.example/users/bob';
		$pollObjectId = 'https://remote.example/questions/42';

		$fetcher = (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
			actorId: $actorId,
			keyId: $actorId . '#main-key',
			inboxUrl: 'https://remote.example/users/bob/inbox',
			publicKeyPem: 'fixture public key',
		));
		$following = new InMemoryFollowingRepository();
		$following->insert(new FollowedActor(
			id: 'follow-remote-bob',
			localUserId: 'alice',
			actorId: $actorId,
			inboxUrl: 'https://remote.example/users/bob/inbox',
			followedAt: $this->clock->now(),
			state: FollowState::Accepted,
		));
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/42',
			objectId: $pollObjectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: 'A remote question',
			contentWarning: null,
			publishedAt: $this->clock->now(),
			objectAuthorId: $actorId,
			objectType: RemoteObjectType::Question,
		));
		$polls = new InMemoryRemotePollRepository();
		$polls->upsert(new RemotePoll(
			objectId: $pollObjectId,
			actorId: $actorId,
			activityId: 'https://remote.example/activities/42',
			title: 'A remote question',
			options: [new RemotePollOption('Yes'), new RemotePollOption('No', 3)],
			multiple: false,
			endsAt: $this->clock->now()->modify('+1 hour'),
			closedAt: null,
			votersCount: 3,
			updatedAt: $this->clock->now(),
		));
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], json_encode([
			'id' => $actorId,
			'inbox' => 'https://remote.example/users/bob/inbox',
		], \JSON_THROW_ON_ERROR)));

		$app = $this->app(
			actors: ['alice'],
			followingRepository: $following,
			remotePostRepository: $remotePosts,
			remotePollRepository: $polls,
			remoteActors: $fetcher,
			httpClient: $http,
			signingKey: RsaKeyPair::generate(),
			remoteActorSearch: new FixedRemoteActorSearch(new RemoteActorProfile(
				actorId: $actorId,
				handle: 'bob@remote.example',
				displayName: 'Remote Bob',
				summary: '',
				avatarUrl: null,
				headerUrl: null,
				aliases: [],
				fetchedAt: $this->clock->now(),
			)),
		);
		$alice = new MastodonClient($app, 'alice', array_merge(self::READ_ALL, self::WRITE_ALL));
		$anonymous = (new MastodonClient($app))->anonymous();

		// The followed remote author appears on the home timeline with its poll.
		$home = $alice->homeTimeline();
		self::assertSame(200, $home->status);
		$remote = null;
		foreach ($home->decodedBody() as $entry) {
			if ($entry['id'] === $pollObjectId) {
				$remote = $entry;
			}
		}
		self::assertNotNull($remote, 'The followed remote Question should be on the home timeline.');
		self::assertNotNull($remote['poll']);
		self::assertSame($pollObjectId, $remote['poll']['id']);
		self::assertSame(3, $remote['poll']['votes_count']);
		self::assertFalse($remote['poll']['voted']);

		// A client reads the poll entity, then votes with choices[].
		$poll = $alice->poll($pollObjectId);
		self::assertSame(200, $poll->status);
		self::assertSame($pollObjectId, $poll->decodedBody()['id']);
		self::assertSame([['title' => 'Yes', 'votes_count' => 0], ['title' => 'No', 'votes_count' => 3]], $poll->decodedBody()['options']);

		$vote = $alice->votePoll($pollObjectId, [0]);
		self::assertSame(200, $vote->status, json_encode($vote->decodedBody()));
		self::assertTrue($vote->decodedBody()['voted']);
		self::assertSame([0], $vote->decodedBody()['own_votes']);

		// Exact remote resolution through search resolve=true and lookup.
		$resolved = $alice->search(['q' => 'bob@remote.example', 'type' => 'accounts', 'resolve' => 'true']);
		self::assertSame(200, $resolved->status, json_encode($resolved->decodedBody()));
		$accounts = $resolved->decodedBody()['accounts'];
		self::assertIsArray($accounts);
		self::assertContains($actorId, array_column($accounts, 'id'));

		$lookup = $alice->lookup('bob@remote.example');
		self::assertSame(200, $lookup->status, json_encode($lookup->decodedBody()));
		self::assertSame($actorId, $lookup->decodedBody()['id']);

		// A remote follow is pending until the remote Accept arrives.
		$pending = $alice->follow('https://remote.example/users/carol');
		// carol is not in the fetcher map: resolution fails honestly.
		self::assertContains($pending->status, [404, 503]);
		self::assertArrayHasKey('error', $pending->decodedBody());

		// Re-following the already-accepted remote actor is idempotent.
		$refollow = $alice->follow($actorId);
		self::assertSame(200, $refollow->status);
		self::assertTrue($refollow->decodedBody()['following']);

		$relationships = $alice->relationships([$actorId]);
		self::assertSame(200, $relationships->status);
		self::assertTrue($relationships->decodedBody()[0]['following']);
		self::assertFalse($relationships->decodedBody()[0]['requested']);

		// Anonymous reads of the remote-backed surface still enforce auth.
		$anonymousHome = $anonymous->homeTimeline();
		self::assertSame(401, $anonymousHome->status);
	}

	public function testBlockFlowAndCredentialUpdateFollowClientCallOrder(): void
	{
		$profiles = new InMemoryLocalActorProfileProvider([
			'alice' => new LocalActorProfile(
				'alice',
				'Alice Example',
				'',
				null,
				null,
				[],
				[],
				false,
				false,
				$this->clock->now(),
			),
		]);
		$app = $this->app(actors: ['alice', 'bob'], localProfiles: $profiles);
		$alice = new MastodonClient($app, 'alice', array_merge(self::READ_ALL, self::WRITE_ALL));

		// The client blocks, repeats idempotently, reads the relationship
		// back, pages the block list, then unblocks.
		$blocked = $alice->block('bob');
		self::assertSame(200, $blocked->status, json_encode($blocked->decodedBody()));
		self::assertTrue($blocked->decodedBody()['blocking']);

		$repeat = $alice->block('bob');
		self::assertSame(200, $repeat->status);
		self::assertTrue($repeat->decodedBody()['blocking']);

		$relationship = $alice->relationships(['bob'])->decodedBody()[0];
		self::assertTrue($relationship['blocking']);

		$blocks = $alice->blocks();
		self::assertSame(200, $blocks->status);
		self::assertSame(['bob'], array_column($blocks->decodedBody(), 'id'));

		$paged = $alice->blocks(['limit' => '1']);
		self::assertSame(200, $paged->status);
		self::assertNotEmpty((string) $paged->header('Link'));

		$unblocked = $alice->unblock('bob');
		self::assertSame(200, $unblocked->status);
		self::assertFalse($unblocked->decodedBody()['blocking']);
		self::assertSame([], $alice->blocks()->decodedBody());

		$selfBlock = $alice->block('alice');
		self::assertSame(422, $selfBlock->status);

		// Credential updates return the account entity like Mastodon.
		$updated = $alice->updateCredentials([
			'display_name' => 'Alice Cooper',
			'note' => 'hello <b>there</b>',
		]);
		self::assertSame(200, $updated->status, json_encode($updated->decodedBody()));
		self::assertSame('Alice Cooper', $updated->decodedBody()['display_name']);

		$account = $alice->account('alice');
		self::assertSame('Alice Cooper', $account->decodedBody()['display_name']);

		// A host without a profile writer answers the honest 503.
		$bare = new MastodonClient($this->app(actors: ['alice']), 'alice', self::WRITE_ALL);
		$unconfigured = $bare->updateCredentials(['display_name' => 'x']);
		self::assertSame(503, $unconfigured->status);
	}

	public function testUnsupportedAndInvalidCallsKeepTheErrorEnvelope(): void
	{
		$app = $this->app(actors: ['alice']);
		$alice = new MastodonClient($app, 'alice', array_merge(self::READ_ALL, self::WRITE_ALL));

		// Validation errors name the Mastodon field vocabulary.
		$invalid = $alice->createStatus(['status' => '   ', 'visibility' => 'public']);
		self::assertSame(422, $invalid->status);
		$error = $invalid->decodedBody()['error'];
		self::assertSame('validation_failed', $error['code']);
		self::assertArrayHasKey('status', $error['fields']);

		$badVisibility = $alice->createStatus(['status' => 'x', 'visibility' => 'everyone']);
		self::assertSame(422, $badVisibility->status);
		self::assertSame('validation_failed', $badVisibility->decodedBody()['error']['code']);

		// Unknown ids are 404 with the stable envelope, not an empty 200.
		$missing = $alice->status('does-not-exist');
		self::assertSame(404, $missing->status);
		self::assertSame('not_found', $missing->decodedBody()['error']['code']);

		$missingPoll = $alice->poll('poll-missing');
		self::assertSame(404, $missingPoll->status);

		// Routes outside the supported matrix are simply absent: the kernel
		// answers 404 rather than fabricating a successful response.
		$unsupported = $app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/instance/peers',
		));
		self::assertSame(404, $unsupported->status);
		self::assertArrayHasKey('error', $unsupported->decodedBody());
	}

	// -- assembly ---------------------------------------------------------

	/**
	 * @param list<string>|null $actors
	 */
	private function app(
		?array $actors = ['alice', 'bob', 'carol'],
		?InMemoryFollowingRepository $followingRepository = null,
		?InMemoryRemotePostRepository $remotePostRepository = null,
		?InMemoryRemotePollRepository $remotePollRepository = null,
		?InMemoryRemoteActorFetcher $remoteActors = null,
		?HttpClient $httpClient = null,
		?RsaKeyPair $signingKey = null,
		?RemoteActorSearch $remoteActorSearch = null,
		?LocalActorProfileProvider $localProfiles = null,
	): Application {
		return Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.name' => 'Aloha Social',
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: $actors === null ? null : new InMemoryActorDirectory($actors),
			followingRepository: $followingRepository,
			remotePostRepository: $remotePostRepository,
			remotePollRepository: $remotePollRepository,
			remoteActors: $remoteActors,
			httpClient: $httpClient,
			signingKey: $signingKey,
			remoteActorSearch: $remoteActorSearch,
			localProfiles: $localProfiles,
		);
	}
}

/** @internal Exact-lookup fake for the remote resolution assertions. */
final class FixedRemoteActorSearch implements RemoteActorSearch
{
	public function __construct(private readonly ?RemoteActorProfile $profile)
	{
	}

	public function lookup(RemoteHandle $handle): ?RemoteActorProfile
	{
		return $this->profile;
	}
}
