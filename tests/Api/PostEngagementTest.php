<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\InMemoryBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

use function array_column;
use function assert;
use function is_array;
use function json_encode;
use function rawurlencode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/posts/{id}/likes|boosts|quotes` and the remote-object twins
 * through the real kernel.
 *
 * Local and observed remote engagement merge into one cursor-paged
 * collection; the parent must be visible to the reader and every member
 * passes the same check, so nothing confirms what the reader cannot open.
 */
final class PostEngagementTest extends TestCase
{
	private const OBJECT = 'https://remote.example/notes/target-1';

	private const ACTOR = 'https://remote.example/users/dave';

	private Application $app;

	private MutableClock $clock;

	private InMemoryFavouriteRepository $favourites;

	private InMemoryBoostRepository $boosts;

	private InMemoryReactionRepository $reactions;

	private InMemoryRemotePostRepository $remotePosts;

	protected function setUp(): void
	{
		$this->clock = new MutableClock('2026-11-11T10:00:00Z');
		$this->favourites = new InMemoryFavouriteRepository();
		$this->boosts = new InMemoryBoostRepository();
		$this->reactions = new InMemoryReactionRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
			favouriteRepository: $this->favourites,
			boostRepository: $this->boosts,
			reactionRepository: $this->reactions,
			remotePostRepository: $this->remotePosts,
		);
	}

	public function testLikesMergeLocalFavouritesAndInboundRemoteLikes(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'hello', 'public'));
		$this->favourites->insert(new Favourite('alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->favourites->insert(new Favourite('carol', $postId, Time::parse('2026-11-11T10:02:00Z')));
		$this->reactions->insert(new Reaction(
			direction: ReactionDirection::In,
			subjectId: self::ACTOR,
			objectId: 'https://social.example/api/v1/likes/remote-1',
			localPostId: $postId,
			kind: ReactionKind::Like,
			emoji: null,
			iconUrl: null,
			activityId: 'https://remote.example/activities/like-1',
			createdAt: Time::parse('2026-11-11T10:03:00Z'),
		));

		$response = $this->get('alice', '/api/v1/posts/' . $postId . '/likes');

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$body = $response->decodedBody();
		self::assertFalse($body['has_more']);
		self::assertCount(3, $body['members']);
		// Newest first: the remote like at 10:03 leads, then carol, then alice.
		self::assertSame(self::ACTOR, $body['members'][0]['account']['id']);
		self::assertSame('carol', $body['members'][1]['account']['id']);
		self::assertSame('alice', $body['members'][2]['account']['id']);
	}

	public function testBoostsMergeLocalBoostsAndRemoteAnnounces(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'boost me', 'public'));
		$objectId = 'https://social.example/api/v1/posts/' . $postId;
		$this->boosts->insert(new Boost('b1', 'alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/announce-1',
			objectId: $objectId,
			actorId: self::ACTOR,
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:02:00Z'),
			audience: Visibility::Public,
		));

		$response = $this->get('carol', '/api/v1/posts/' . $postId . '/boosts');

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$body = $response->decodedBody();
		self::assertSame([self::ACTOR, 'alice'], array_column(array_column($body['members'], 'account'), 'id'));
	}

	public function testQuotesListAcceptedQuotesNewestFirst(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'quoted words', 'public'));
		$this->clock->advance(60);
		$this->createPost('alice', 'first quote', 'public', quotedPostId: $postId);
		$this->clock->advance(60);
		$this->createPost('carol', 'second quote', 'public', quotedPostId: $postId);
		// A reply is not a quote and must not appear.
		$this->clock->advance(60);
		$this->createPost('alice', 'just a reply', 'public', inReplyToId: $postId);

		$response = $this->get('bob', '/api/v1/posts/' . $postId . '/quotes');

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$body = $response->decodedBody();
		self::assertSame(
			['second quote', 'first quote'],
			array_column($body['posts'], 'content'),
		);
	}

	public function testCollectionsPageWithAStableCursor(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'paged', 'public'));
		$this->favourites->insert(new Favourite('alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->favourites->insert(new Favourite('bob', $postId, Time::parse('2026-11-11T10:02:00Z')));
		$this->favourites->insert(new Favourite('carol', $postId, Time::parse('2026-11-11T10:03:00Z')));

		$first = $this->get('alice', '/api/v1/posts/' . $postId . '/likes', ['limit' => '2']);
		self::assertSame(200, $first->status);
		$body = $first->decodedBody();
		self::assertTrue($body['has_more']);
		self::assertSame(['carol', 'bob'], array_column(array_column($body['members'], 'account'), 'id'));
		self::assertNotNull($body['next_before']);
		self::assertNotNull($body['next_before_id']);

		$second = $this->get('alice', '/api/v1/posts/' . $postId . '/likes', [
			'limit' => '2',
			'before' => (string) $body['next_before'],
			'before_id' => (string) $body['next_before_id'],
		]);
		self::assertSame(200, $second->status);
		$next = $second->decodedBody();
		self::assertFalse($next['has_more']);
		self::assertSame(['alice'], array_column(array_column($next['members'], 'account'), 'id'));
	}

	public function testAHiddenParentAnswersNotFound(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'followers only', 'followers'));
		$this->favourites->insert(new Favourite('bob', $postId, Time::parse('2026-11-11T10:01:00Z')));

		// carol neither follows bob nor wrote the post.
		self::assertSame(404, $this->get('carol', '/api/v1/posts/' . $postId . '/likes')->status);
		self::assertSame(404, $this->get('carol', '/api/v1/posts/' . $postId . '/boosts')->status);
		self::assertSame(404, $this->get('carol', '/api/v1/posts/' . $postId . '/quotes')->status);
		// The author still reads her own collection.
		self::assertSame(200, $this->get('bob', '/api/v1/posts/' . $postId . '/likes')->status);
	}

	public function testAnUnknownPostAnswersNotFound(): void
	{
		self::assertSame(404, $this->get('alice', '/api/v1/posts/no-such-post/likes')->status);
	}

	public function testRemoteCollectionsListObservedEngagementOnly(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: self::ACTOR,
			kind: RemotePostKind::Post,
			content: 'remote target',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			objectAuthorId: self::ACTOR,
			audience: Visibility::Public,
		));
		// A local account's outbound like and a remote actor's stored boost.
		$this->reactions->insert(new Reaction(
			direction: ReactionDirection::Out,
			subjectId: 'alice',
			objectId: self::OBJECT,
			localPostId: null,
			kind: ReactionKind::Like,
			emoji: null,
			iconUrl: null,
			activityId: 'https://social.example/api/v1/likes/out-1',
			createdAt: Time::parse('2026-11-11T10:01:00Z'),
		));
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/announce-1',
			objectId: self::OBJECT,
			actorId: 'https://remote.example/users/erin',
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:02:00Z'),
			audience: Visibility::Public,
		));
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/create-quote-1',
			objectId: 'https://remote.example/notes/quote-1',
			actorId: 'https://remote.example/users/frank',
			kind: RemotePostKind::Post,
			content: 'a remote quote',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:03:00Z'),
			objectAuthorId: 'https://remote.example/users/frank',
			quotedObjectId: self::OBJECT,
			audience: Visibility::Public,
		));

		$encoded = rawurlencode(self::OBJECT);

		$likes = $this->get('bob', '/api/v1/remote-posts/' . $encoded . '/likes');
		self::assertSame(200, $likes->status, (string) json_encode($likes->decodedBody()));
		self::assertSame(['alice'], array_column(array_column($likes->decodedBody()['members'], 'account'), 'id'));

		$boosts = $this->get('bob', '/api/v1/remote-posts/' . $encoded . '/boosts');
		self::assertSame(200, $boosts->status);
		self::assertSame(
			['https://remote.example/users/erin'],
			array_column(array_column($boosts->decodedBody()['members'], 'account'), 'id'),
		);

		$quotes = $this->get('bob', '/api/v1/remote-posts/' . $encoded . '/quotes');
		self::assertSame(200, $quotes->status);
		self::assertSame(['a remote quote'], array_column($quotes->decodedBody()['posts'], 'content'));
	}

	public function testAnUnknownRemoteObjectAnswersNotFound(): void
	{
		self::assertSame(
			404,
			$this->get('alice', '/api/v1/remote-posts/' . rawurlencode('https://remote.example/notes/missing') . '/likes')->status,
		);
	}

	public function testMastodonFavouritedByListsObservedAccounts(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'liked', 'public'));
		$this->favourites->insert(new Favourite('alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->favourites->insert(new Favourite('carol', $postId, Time::parse('2026-11-11T10:02:00Z')));

		$response = $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $postId . '/favourited_by',
			userId: 'bob',
			scopes: ['read:statuses'],
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$accounts = $response->decodedBody();
		assert(is_array($accounts));
		self::assertSame(['carol', 'alice'], array_column($accounts, 'id'));
	}

	public function testMastodonEngagementListsPageByAccountCursor(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'liked', 'public'));
		$this->favourites->insert(new Favourite('alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->favourites->insert(new Favourite('carol', $postId, Time::parse('2026-11-11T10:02:00Z')));

		$first = $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $postId . '/favourited_by',
			query: ['limit' => '1'],
			userId: 'bob',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $first->status, (string) json_encode($first->decodedBody()));
		$firstBody = $first->decodedBody();
		assert(is_array($firstBody));
		self::assertSame(['carol'], array_column($firstBody, 'id'));
		self::assertStringContainsString('max_id=carol', (string) $first->header('Link'));

		$second = $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $postId . '/favourited_by',
			query: ['limit' => '1', 'max_id' => 'carol'],
			userId: 'bob',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $second->status, (string) json_encode($second->decodedBody()));
		self::assertSame(['alice'], array_column((array) $second->decodedBody(), 'id'));

		foreach (['since_id', 'min_id'] as $parameter) {
			$forward = $this->app->handle(new Request(
				'GET',
				'/api/mastodon/v1/statuses/' . $postId . '/favourited_by',
				query: [$parameter => 'alice'],
				userId: 'bob',
				scopes: ['read:statuses'],
			));
			self::assertSame(200, $forward->status, (string) json_encode($forward->decodedBody()));
			self::assertSame(['carol'], array_column((array) $forward->decodedBody(), 'id'));
		}

		$combined = $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $postId . '/favourited_by',
			query: ['max_id' => 'carol', 'min_id' => 'alice'],
			userId: 'bob',
			scopes: ['read:statuses'],
		));
		self::assertSame(422, $combined->status);

		self::assertSame(404, $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $postId . '/favourited_by',
			query: ['max_id' => 'nobody'],
			userId: 'bob',
			scopes: ['read:statuses'],
		))->status);

		// The rebloggers twin pages the same way over boosts.
		$this->boosts->insert(new Boost('b1', 'alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->boosts->insert(new Boost('b2', 'carol', $postId, Time::parse('2026-11-11T10:02:00Z')));
		$reblogPage = $this->app->handle(new Request(
			'GET',
			'/api/mastodon/v1/statuses/' . $postId . '/rebloggers',
			query: ['limit' => '1', 'max_id' => 'carol'],
			userId: 'bob',
			scopes: ['read:statuses'],
		));
		self::assertSame(200, $reblogPage->status, (string) json_encode($reblogPage->decodedBody()));
		self::assertSame(['alice'], array_column((array) $reblogPage->decodedBody(), 'id'));
	}

	/**
	 * @param array<string, string> $query
	 */
	private function get(string $userId, string $path, array $query = []): Response
	{
		return $this->app->handle(new Request('GET', $path, $query, userId: $userId));
	}

	private function createPost(
		string $authorId,
		string $content,
		string $visibility,
		?string $inReplyToId = null,
		?string $quotedPostId = null,
	): Response {
		return $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'visibility' => $visibility,
				'in_reply_to_id' => $inReplyToId,
				'quoted_post_id' => $quotedPostId,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));
	}

	private function createPostId(Response $response): string
	{
		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));
		$body = $response->decodedBody();
		assert(is_array($body) && is_array($body['post']));

		return (string) $body['post']['id'];
	}
}
