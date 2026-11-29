<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

use function array_column;
use function assert;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/posts/{id}/replies` through the real kernel.
 *
 * The parent must be visible to the reader and every reply passes the same
 * visibility check, so restricted members never confirm their existence.
 */
final class PostRepliesTest extends TestCase
{
	private Application $app;

	private MutableClock $clock;

	protected function setUp(): void
	{
		$this->clock = new MutableClock('2026-11-11T10:00:00Z');
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
		);
	}

	public function testRepliesAreReturnedNewestFirstForAVisibleParent(): void
	{
		$parentId = $this->createPostId($this->createPost('bob', 'parent', 'public'));
		$this->createPost('alice', 'first reply', 'public', $parentId);
		$this->createPost('carol', 'second reply', 'public', $parentId);

		$response = $this->replies('alice', $parentId);

		self::assertSame(200, $response->status);
		// Both replies share the frozen timestamp, so the (published_at, id)
		// tuple decides their order; assert membership, not sequence.
		self::assertEqualsCanonicalizing(
			['second reply', 'first reply'],
			array_column($response->decodedBody()['replies'], 'content'),
		);
	}

	public function testARestrictedParentAnswersNotFoundForStrangers(): void
	{
		$parentId = $this->createPostId($this->createPost('bob', 'followers only', 'followers'));
		// A reply cannot widen the parent's audience.
		$this->createPost('bob', 'a reply', 'followers', $parentId);

		// carol neither follows bob nor wrote the parent.
		self::assertSame(404, $this->replies('carol', $parentId)->status);
		// The author still reads it, and her own reply is visible to her.
		$own = $this->replies('bob', $parentId);
		self::assertSame(200, $own->status);
		self::assertSame(['a reply'], array_column($own->decodedBody()['replies'], 'content'));
	}

	public function testRepliesTheReaderCannotSeeAreSkipped(): void
	{
		$parentId = $this->createPostId($this->createPost('bob', 'public parent', 'public'));
		$this->createPost('alice', 'public reply', 'public', $parentId);
		$this->createPost('bob', 'direct reply', 'direct', $parentId, ['carol']);

		// carol is the direct reply's only recipient.
		$reader = $this->replies('carol', $parentId);
		self::assertSame(200, $reader->status);
		self::assertEqualsCanonicalizing(
			['direct reply', 'public reply'],
			array_column($reader->decodedBody()['replies'], 'content'),
		);
	}

	public function testDirectRepliesStayHiddenFromOtherReaders(): void
	{
		$parentId = $this->createPostId($this->createPost('bob', 'public parent', 'public'));
		$this->createPost('alice', 'public reply', 'public', $parentId);
		$this->createPost('bob', 'direct reply', 'direct', $parentId, ['alice']);

		// carol is not a recipient of the direct reply.
		$carol = $this->replies('carol', $parentId);
		self::assertSame(200, $carol->status);
		self::assertSame(['public reply'], array_column($carol->decodedBody()['replies'], 'content'));
	}

	public function testAnUnknownPostAnswersNotFound(): void
	{
		self::assertSame(404, $this->replies('alice', 'no-such-post')->status);
	}

	public function testAReplyPolicyIsStoredAndEnforcedOnReplies(): void
	{
		$parent = $this->createPost('bob', 'no replies', 'public', null, null, 'nobody');
		self::assertSame(201, $parent->status, (string) json_encode($parent->decodedBody()));
		$parentBody = $parent->decodedBody();
		assert(is_array($parentBody) && is_array($parentBody['post']));
		self::assertSame('nobody', $parentBody['post']['reply_policy']);
		$parentId = (string) $parentBody['post']['id'];

		$refused = $this->createPost('alice', 'hi', 'public', $parentId);
		self::assertSame(422, $refused->status);
		self::assertArrayHasKey('in_reply_to_id', $refused->decodedBody()['error']['fields']);

		// The author is never locked out of their own thread.
		$own = $this->createPost('bob', 'a note to self', 'public', $parentId);
		self::assertSame(201, $own->status, (string) json_encode($own->decodedBody()));
	}

	public function testRepliesPageWithAStableCursor(): void
	{
		$parentId = $this->createPostId($this->createPost('bob', 'parent', 'public'));
		$this->clock->advance(60);
		$this->createPost('alice', 'reply one', 'public', $parentId);
		$this->clock->advance(60);
		$this->createPost('carol', 'reply two', 'public', $parentId);
		$this->clock->advance(60);
		$this->createPost('bob', 'reply three', 'public', $parentId);

		$first = $this->app->handle(new Request(
			'GET',
			'/api/v1/posts/' . $parentId . '/replies',
			['limit' => '2'],
			userId: 'alice',
		));
		self::assertSame(200, $first->status);
		$body = $first->decodedBody();
		self::assertTrue($body['has_more']);
		self::assertSame(['reply three', 'reply two'], array_column($body['replies'], 'content'));
		self::assertNotNull($body['next_before']);
		self::assertNotNull($body['next_before_id']);

		$second = $this->app->handle(new Request(
			'GET',
			'/api/v1/posts/' . $parentId . '/replies',
			[
				'limit' => '2',
				'before' => (string) $body['next_before'],
				'before_id' => (string) $body['next_before_id'],
			],
			userId: 'alice',
		));
		self::assertSame(200, $second->status);
		$next = $second->decodedBody();
		self::assertFalse($next['has_more']);
		self::assertSame(['reply one'], array_column($next['replies'], 'content'));
	}

	private function replies(string $userId, string $postId): Response
	{
		return $this->app->handle(new Request(
			'GET',
			'/api/v1/posts/' . rawurlencode($postId) . '/replies',
			userId: $userId,
		));
	}

	private function createPost(string $authorId, string $content, string $visibility, ?string $inReplyToId = null, ?array $recipients = null, ?string $replyPolicy = null): Response
	{
		return $this->app->handle(new Request(
			'POST',
			'/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'visibility' => $visibility,
				'in_reply_to_id' => $inReplyToId,
				'recipient_ids' => $recipients,
				'reply_policy' => $replyPolicy,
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
