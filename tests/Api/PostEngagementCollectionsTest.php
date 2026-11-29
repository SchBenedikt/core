<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Contract\Routes;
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

use function assert;
use function is_array;
use function json_encode;
use function parse_str;
use function parse_url;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /@{handle}/{token}/replies|likes|shares` through the real kernel.
 *
 * The per-post ActivityPub engagement collections serve the same observed,
 * cursor-paged membership the REST collections do, addressed under the
 * author's actor URL like the reference's `/@{username}/{token}/…` paths.
 * An anonymous peer sees only what the detail read would show it, and the
 * collection never claims a peer-reported total.
 */
final class PostEngagementCollectionsTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/dave';

	private const BASE = 'https://social.example';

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
					'instance.url' => self::BASE,
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
			favouriteRepository: $this->favourites,
			boostRepository: $this->boosts,
			reactionRepository: $this->reactions,
			remotePostRepository: $this->remotePosts,
		);
	}

	public function testTheRoutesAreDeclaredUnderTheActorPath(): void
	{
		self::assertSame('/@{handle}/{token}/replies', Routes::manifest()->find('actors.post.replies')?->path);
		self::assertSame('/@{handle}/{token}/likes', Routes::manifest()->find('actors.post.likes')?->path);
		self::assertSame('/@{handle}/{token}/shares', Routes::manifest()->find('actors.post.shares')?->path);
	}

	public function testTheRootIsAnOrderedCollectionWithoutClaimingATotal(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'collections', 'public'));

		$response = $this->get(null, $this->collectionPath('bob', $postId, 'likes'));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame('application/activity+json; charset=utf-8', $response->header('Content-Type'));

		$collection = $response->decodedBody();
		$id = self::BASE . '/@bob/' . $postId . '/likes';
		self::assertSame('https://www.w3.org/ns/activitystreams', $collection['@context']);
		self::assertSame($id, $collection['id']);
		self::assertSame('OrderedCollection', $collection['type']);
		self::assertArrayNotHasKey('totalItems', $collection);
		self::assertArrayNotHasKey('orderedItems', $collection);
		self::assertSame($id . '?limit=20', $collection['first']);
	}

	public function testTheNoteDocumentLinksItsEngagementCollections(): void
	{
		$postId = $this->createPostId($this->createPost('alice', 'linked', 'public'));

		$response = $this->app->handle(new Request(
			'GET',
			'/api/v1/posts/' . $postId,
			headers: ['Accept' => 'application/activity+json'],
		));

		self::assertSame(200, $response->status);
		$note = $response->decodedBody();
		$base = self::BASE . '/@alice/' . $postId;
		self::assertSame($base . '/replies', $note['replies']);
		self::assertSame($base . '/likes', $note['likes']);
		self::assertSame($base . '/shares', $note['shares']);
	}

	public function testLikesListObservedActorsAsCanonicalIds(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'liked', 'public'));
		$this->favourites->insert(new Favourite('alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->favourites->insert(new Favourite('carol', $postId, Time::parse('2026-11-11T10:02:00Z')));
		$this->reactions->insert(new Reaction(
			direction: ReactionDirection::In,
			subjectId: self::ACTOR,
			objectId: self::BASE . '/api/v1/likes/remote-1',
			localPostId: $postId,
			kind: ReactionKind::Like,
			emoji: null,
			iconUrl: null,
			activityId: 'https://remote.example/activities/like-1',
			createdAt: Time::parse('2026-11-11T10:03:00Z'),
		));

		$response = $this->get('carol', $this->collectionPath('bob', $postId, 'likes'), ['limit' => '20']);

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$page = $response->decodedBody();
		self::assertSame('OrderedCollectionPage', $page['type']);
		self::assertSame(self::BASE . '/@bob/' . $postId . '/likes', $page['partOf']);
		// Newest first: the remote like leads, then carol, then alice.
		self::assertSame(
			[self::ACTOR, self::BASE . '/@carol', self::BASE . '/@alice'],
			$page['orderedItems'],
		);
		self::assertArrayNotHasKey('next', $page);
	}

	public function testSharesListObservedBoosters(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'shared', 'public'));
		$objectId = self::BASE . '/api/v1/posts/' . $postId;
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

		$response = $this->get(null, $this->collectionPath('bob', $postId, 'shares'), ['limit' => '20']);

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame(
			[self::ACTOR, self::BASE . '/@alice'],
			$response->decodedBody()['orderedItems'],
		);
	}

	public function testRepliesListNoteIdsNewestFirst(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'parent', 'public'));
		$this->clock->advance(60);
		$first = $this->createPostId($this->createPost('alice', 'first reply', 'public', inReplyToId: $postId));
		$this->clock->advance(60);
		$second = $this->createPostId($this->createPost('carol', 'second reply', 'public', inReplyToId: $postId));

		$response = $this->get(null, $this->collectionPath('bob', $postId, 'replies'), ['limit' => '20']);

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame(
			[
				self::BASE . '/api/v1/posts/' . $second,
				self::BASE . '/api/v1/posts/' . $first,
			],
			$response->decodedBody()['orderedItems'],
		);
	}

	public function testTheCursorPagesThroughTheCollection(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'paged', 'public'));
		$this->favourites->insert(new Favourite('alice', $postId, Time::parse('2026-11-11T10:01:00Z')));
		$this->favourites->insert(new Favourite('bob', $postId, Time::parse('2026-11-11T10:02:00Z')));
		$this->favourites->insert(new Favourite('carol', $postId, Time::parse('2026-11-11T10:03:00Z')));

		$first = $this->get(null, $this->collectionPath('bob', $postId, 'likes'), ['limit' => '2']);
		self::assertSame(200, $first->status);
		$page = $first->decodedBody();
		self::assertSame(
			[self::BASE . '/@carol', self::BASE . '/@bob'],
			$page['orderedItems'],
		);
		self::assertNotNull($page['next']);

		// The next link is canonical: same collection id plus the REST cursor pair.
		$nextUrl = (string) $page['next'];
		self::assertStringStartsWith(self::BASE . '/@bob/' . $postId . '/likes?', $nextUrl);

		$query = [];
		parse_str((string) parse_url($nextUrl, PHP_URL_QUERY), $query);
		self::assertSame('2', (string) ($query['limit'] ?? ''));
		self::assertArrayHasKey('before', $query);
		self::assertArrayHasKey('before_id', $query);

		$second = $this->app->handle(new Request(
			'GET',
			(string) parse_url($nextUrl, PHP_URL_PATH),
			$query,
		));

		self::assertSame(200, $second->status, (string) json_encode($second->decodedBody()));
		$rest = $second->decodedBody();
		self::assertSame([self::BASE . '/@alice'], $rest['orderedItems']);
		self::assertArrayNotHasKey('next', $rest);
	}

	public function testAHiddenParentAnswersNotFound(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'followers only', 'followers'));
		$this->favourites->insert(new Favourite('bob', $postId, Time::parse('2026-11-11T10:01:00Z')));

		// An anonymous peer and an unrelated local reader both get the same 404.
		self::assertSame(404, $this->get(null, $this->collectionPath('bob', $postId, 'likes'))->status);
		self::assertSame(404, $this->get('carol', $this->collectionPath('bob', $postId, 'likes'))->status);
		self::assertSame(404, $this->get(null, $this->collectionPath('bob', $postId, 'replies'))->status);
		self::assertSame(404, $this->get(null, $this->collectionPath('bob', $postId, 'shares'))->status);
		// The author still reads her own collection.
		self::assertSame(200, $this->get('bob', $this->collectionPath('bob', $postId, 'likes'), ['limit' => '20'])->status);
	}

	public function testAnUnknownPostOrWrongAuthorAnswersNotFound(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'mine', 'public'));

		self::assertSame(404, $this->get(null, $this->collectionPath('bob', 'no-such-post', 'likes'))->status);
		// The post exists but not under alice's actor path.
		self::assertSame(404, $this->get(null, $this->collectionPath('alice', $postId, 'likes'))->status);
	}

	public function testARestrictedReplyStaysOutOfTheAnonymousCollection(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'parent', 'public'));
		$this->createPost('alice', 'followers reply', 'followers', inReplyToId: $postId);
		$this->clock->advance(60);
		$open = $this->createPostId($this->createPost('carol', 'public reply', 'public', inReplyToId: $postId));

		$response = $this->get(null, $this->collectionPath('bob', $postId, 'replies'), ['limit' => '20']);

		self::assertSame(200, $response->status);
		self::assertSame(
			[self::BASE . '/api/v1/posts/' . $open],
			$response->decodedBody()['orderedItems'],
		);

		// alice's own followers-only reply is still hidden from carol, who does
		// not follow alice — the collection never confirms it exists.
		$asCarol = $this->get('carol', $this->collectionPath('bob', $postId, 'replies'), ['limit' => '20']);
		self::assertSame([self::BASE . '/api/v1/posts/' . $open], $asCarol->decodedBody()['orderedItems']);
	}

	public function testAMalformedCursorAnswersBadRequest(): void
	{
		$postId = $this->createPostId($this->createPost('bob', 'cursor', 'public'));

		$response = $this->get(null, $this->collectionPath('bob', $postId, 'likes'), [
			'before' => 'not-a-timestamp',
			'before_id' => 'x',
		]);

		self::assertSame(400, $response->status);
		self::assertSame('invalid_cursor', $response->decodedBody()['error']['code']);
	}

	private function collectionPath(string $handle, string $postId, string $kind): string
	{
		return '/@' . $handle . '/' . $postId . '/' . $kind;
	}

	/**
	 * @param array<string, string> $query
	 */
	private function get(?string $userId, string $path, array $query = []): Response
	{
		return $this->app->handle(new Request('GET', $path, $query, userId: $userId));
	}

	private function createPost(
		string $authorId,
		string $content,
		string $visibility,
		?string $inReplyToId = null,
	): Response {
		return $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'visibility' => $visibility,
				'in_reply_to_id' => $inReplyToId,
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
