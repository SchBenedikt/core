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
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\CountingFavouriteRepository;
use PHPUnit\Framework\TestCase;

/**
 * The owner-scoped conversation surface: list, detail, unread, read-all,
 * delete and the Mastodon `Conversation` projection over the same threads.
 */
final class ConversationApiTest extends TestCase
{
	private Application $app;
	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
		);
	}

	public function testTheListShowsThreadsWithParticipantsAndNoE2eeClaim(): void
	{
		$root = $this->post('hello bob', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$reply = $this->post('hi alice', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $root['id'])->decodedBody()['post'];

		$response = $this->app->handle(new Request('GET', '/api/v1/conversations', userId: 'alice'));
		self::assertSame(200, $response->status, json_encode($response->decodedBody(), JSON_THROW_ON_ERROR));
		$body = $response->decodedBody();
		self::assertFalse($body['has_more']);
		self::assertCount(1, $body['conversations']);

		$conversation = $body['conversations'][0];
		self::assertSame($root['id'], $conversation['id']);
		self::assertTrue($conversation['unread']);
		self::assertFalse($conversation['muted']);
		self::assertFalse($conversation['e2ee']);
		self::assertSame(['bob'], $conversation['participants']);
		self::assertSame($reply['id'], $conversation['last_message']['id']);

		// Bob sees the same stable thread id; the participants are the other
		// party only — never an account merely named in the text.
		$bob = $this->app->handle(new Request('GET', '/api/v1/conversations', userId: 'bob'))->decodedBody();
		self::assertSame($root['id'], $bob['conversations'][0]['id']);
		self::assertSame(['alice'], $bob['conversations'][0]['participants']);
	}

	public function testDetailReturnsTheThreadAndPagesItsMessages(): void
	{
		$root = $this->post('one', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$second = $this->post('two', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $root['id'])->decodedBody()['post'];
		$this->clock->advance(1);
		$third = $this->post('three', 'direct', recipientIds: ['bob'], inReplyToId: $second['id'])->decodedBody()['post'];

		// Any message id resolves to the same conversation.
		$response = $this->app->handle(new Request(
			'GET',
			'/api/v1/conversations/' . $second['id'],
			query: ['limit' => '2'],
			userId: 'alice',
		));
		self::assertSame(200, $response->status);
		$body = $response->decodedBody();
		self::assertSame($root['id'], $body['conversation']['id']);
		self::assertSame([$third['id'], $second['id']], array_column($body['messages'], 'id'));
		self::assertTrue($body['has_more']);
		self::assertNotNull($body['next_before_id']);

		$rest = $this->app->handle(new Request(
			'GET',
			'/api/v1/conversations/' . $root['id'],
			query: [
				'limit' => '2',
				'before' => $body['next_before'],
				'before_id' => $body['next_before_id'],
			],
			userId: 'alice',
		));
		self::assertSame(200, $rest->status);
		$restBody = $rest->decodedBody();
		self::assertSame([$root['id']], array_column($restBody['messages'], 'id'));
		self::assertFalse($restBody['has_more']);
	}

	public function testUnreadCountReadAllAndTheMastodonEquivalents(): void
	{
		$first = $this->post('to bob', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$second = $this->post('to carol', 'direct', recipientIds: ['carol'])->decodedBody()['post'];
		// Messages the account sent itself never count as unread.
		self::assertSame(
			['count' => 0],
			$this->app->handle(new Request('GET', '/api/v1/conversations/unread_count', userId: 'alice'))->decodedBody(),
		);

		$this->clock->advance(1);
		$this->post('reply', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $first['id'])->decodedBody()['post'];
		$this->clock->advance(1);
		$this->post('reply', 'direct', authorId: 'carol', recipientIds: ['alice'], inReplyToId: $second['id'])->decodedBody()['post'];

		$count = $this->app->handle(new Request('GET', '/api/v1/conversations/unread_count', userId: 'alice'));
		self::assertSame(['count' => 2], $count->decodedBody());

		$readAll = $this->app->handle(new Request('POST', '/api/v1/conversations/read_all', userId: 'alice'));
		self::assertSame(200, $readAll->status);
		self::assertSame(['count' => 2], $readAll->decodedBody());
		self::assertSame(
			['count' => 0],
			$this->app->handle(new Request('GET', '/api/v1/conversations/unread_count', userId: 'alice'))->decodedBody(),
		);
		$list = $this->app->handle(new Request('GET', '/api/v1/conversations', userId: 'alice'))->decodedBody();
		foreach ($list['conversations'] as $conversation) {
			self::assertFalse($conversation['unread']);
		}

		// A new message re-opens one thread; reading it through the compatible
		// route marks the whole thread read and answers the entity.
		$this->clock->advance(1);
		$this->post('again', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $first['id'])->decodedBody()['post'];

		$mastodon = MastodonApiConfig::DEFAULT_PREFIX;
		$unread = $this->app->handle(new Request(
			'GET',
			$mastodon . '/conversations/unread_count',
			userId: 'alice',
			scopes: ['read:conversations'],
		));
		self::assertSame(200, $unread->status);
		self::assertSame(['count' => 1], $unread->decodedBody());

		$read = $this->app->handle(new Request(
			'POST',
			$mastodon . '/conversations/' . $first['id'] . '/read',
			userId: 'alice',
			scopes: ['write:conversations'],
		));
		self::assertSame(200, $read->status);
		$entity = $read->decodedBody();
		self::assertSame($first['id'], $entity['id']);
		self::assertFalse($entity['unread']);
		self::assertSame(['bob'], array_column($entity['accounts'], 'id'));
	}

	public function testDeleteRemovesTheThreadUntilANewerMessageArrives(): void
	{
		$root = $this->post('hello', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$this->post('reply', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $root['id'])->decodedBody()['post'];

		$deleted = $this->app->handle(new Request('DELETE', '/api/v1/conversations/' . $root['id'], userId: 'alice'));
		self::assertSame(200, $deleted->status);
		self::assertSame(['conversation_id' => $root['id'], 'dismissed' => true], $deleted->decodedBody());

		$list = $this->app->handle(new Request('GET', '/api/v1/conversations', userId: 'alice'))->decodedBody();
		self::assertSame([], $list['conversations']);
		self::assertSame(
			['count' => 0],
			$this->app->handle(new Request('GET', '/api/v1/conversations/unread_count', userId: 'alice'))->decodedBody(),
		);
		// The thread itself is still readable by id; nothing was deleted.
		self::assertSame(200, $this->app->handle(new Request('GET', '/api/v1/conversations/' . $root['id'], userId: 'alice'))->status);

		$this->clock->advance(1);
		$this->post('new reply', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $root['id'])->decodedBody()['post'];
		$list = $this->app->handle(new Request('GET', '/api/v1/conversations', userId: 'alice'))->decodedBody();
		self::assertCount(1, $list['conversations']);
		self::assertSame($root['id'], $list['conversations'][0]['id']);
	}

	public function testForeignMissingAndNonDirectIdsAreNotFound(): void
	{
		$root = $this->post('secret', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$public = $this->post('public', 'public')->decodedBody()['post'];

		foreach (['GET', 'DELETE'] as $method) {
			self::assertSame(404, $this->app->handle(new Request($method, '/api/v1/conversations/' . $root['id'], userId: 'carol'))->status);
		}
		self::assertSame(404, $this->app->handle(new Request('GET', '/api/v1/conversations/' . $public['id'], userId: 'alice'))->status);
		self::assertSame(404, $this->app->handle(new Request('GET', '/api/v1/conversations/missing', userId: 'alice'))->status);
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/conversations'))->status);
	}

	public function testTheListPagesByMessageCursor(): void
	{
		$ids = [];
		foreach (['bob', 'carol'] as $index => $recipient) {
			$this->clock->advance(1);
			$ids[] = $this->post('thread ' . $index, 'direct', recipientIds: [$recipient])->decodedBody()['post']['id'];
		}
		$this->clock->advance(1);
		$third = $this->post('thread 2', 'direct', authorId: 'bob', recipientIds: ['alice'])->decodedBody()['post']['id'];
		$ids[] = $third;

		$first = $this->app->handle(new Request(
			'GET',
			'/api/v1/conversations',
			query: ['limit' => '2'],
			userId: 'alice',
		))->decodedBody();
		self::assertTrue($first['has_more']);
		self::assertCount(2, $first['conversations']);
		// Newest message first: the bob-authored thread is newest.
		self::assertSame($third, $first['conversations'][0]['id']);

		$second = $this->app->handle(new Request(
			'GET',
			'/api/v1/conversations',
			query: [
				'limit' => '2',
				'before' => $first['next_before'],
				'before_id' => $first['next_before_id'],
			],
			userId: 'alice',
		))->decodedBody();
		self::assertFalse($second['has_more']);
		$seen = array_merge(
			array_column($first['conversations'], 'id'),
			array_column($second['conversations'], 'id'),
		);
		sort($seen);
		sort($ids);
		self::assertSame($ids, $seen);
	}

	public function testTheMastodonListProjectsConversationEntities(): void
	{
		$root = $this->post('hello', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$reply = $this->post('reply', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $root['id'])->decodedBody()['post'];

		$mastodon = MastodonApiConfig::DEFAULT_PREFIX;
		$list = $this->app->handle(new Request(
			'GET',
			$mastodon . '/conversations',
			userId: 'alice',
			scopes: ['read'],
		));
		self::assertSame(200, $list->status);
		$entities = $list->decodedBody();
		self::assertCount(1, $entities);
		self::assertSame($root['id'], $entities[0]['id']);
		self::assertTrue($entities[0]['unread']);
		self::assertSame(['bob'], array_column($entities[0]['accounts'], 'id'));
		self::assertSame($reply['id'], $entities[0]['last_status']['id']);

		// The broad `read` grant covers the granular scope; writes need their own.
		self::assertSame(403, $this->app->handle(new Request(
			'DELETE',
			$mastodon . '/conversations/' . $root['id'],
			userId: 'alice',
			scopes: ['read:conversations'],
		))->status);

		$deleted = $this->app->handle(new Request(
			'DELETE',
			$mastodon . '/conversations/' . $root['id'],
			userId: 'alice',
			scopes: ['write:conversations'],
		));
		self::assertSame(200, $deleted->status);
		self::assertSame([], $deleted->decodedBody());
		$after = $this->app->handle(new Request(
			'GET',
			$mastodon . '/conversations',
			userId: 'alice',
			scopes: ['read:conversations'],
		))->decodedBody();
		self::assertSame([], $after);
	}

	public function testTheMastodonListPagesForwardWithSinceAndMinId(): void
	{
		$first = $this->post('older', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$newer = $this->post('newer', 'direct', recipientIds: ['carol'])->decodedBody()['post'];

		$mastodon = MastodonApiConfig::DEFAULT_PREFIX;
		foreach (['since_id', 'min_id'] as $parameter) {
			$response = $this->app->handle(new Request(
				'GET',
				$mastodon . '/conversations',
				query: [$parameter => $first['id']],
				userId: 'alice',
				scopes: ['read:conversations'],
			));
			self::assertSame(200, $response->status, json_encode($response->decodedBody(), JSON_THROW_ON_ERROR));
			self::assertSame([$newer['id']], array_column($response->decodedBody(), 'id'));
		}

		$combined = $this->app->handle(new Request(
			'GET',
			$mastodon . '/conversations',
			query: ['max_id' => $newer['id'], 'min_id' => $first['id']],
			userId: 'alice',
			scopes: ['read:conversations'],
		));
		self::assertSame(422, $combined->status);
		self::assertSame(404, $this->app->handle(new Request(
			'GET',
			$mastodon . '/conversations',
			query: ['since_id' => 'missing'],
			userId: 'alice',
			scopes: ['read:conversations'],
		))->status);
	}

	public function testAMutedConversationReportsTheMute(): void
	{
		$root = $this->post('hello', 'direct', recipientIds: ['bob'])->decodedBody()['post'];

		$mute = $this->app->handle(new Request('POST', '/api/v1/conversations/' . $root['id'] . '/mute', userId: 'alice'));
		self::assertSame(201, $mute->status, json_encode($mute->decodedBody(), JSON_THROW_ON_ERROR));

		$list = $this->app->handle(new Request('GET', '/api/v1/conversations', userId: 'alice'))->decodedBody();
		self::assertTrue($list['conversations'][0]['muted']);
	}

	public function testMastodonConversationsPresentLastStatusesInOneBatch(): void
	{
		$favourites = new CountingFavouriteRepository();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
			favouriteRepository: $favourites,
		);

		$rootB = $this->post('hello bob', 'direct', recipientIds: ['bob'])->decodedBody()['post'];
		$this->clock->advance(1);
		$replyB = $this->post('hi alice', 'direct', authorId: 'bob', recipientIds: ['alice'], inReplyToId: $rootB['id'])->decodedBody()['post'];
		$this->clock->advance(1);
		$rootC = $this->post('hello carol', 'direct', recipientIds: ['carol'])->decodedBody()['post'];
		$this->clock->advance(1);
		$replyC = $this->post('hi alice too', 'direct', authorId: 'carol', recipientIds: ['alice'], inReplyToId: $rootC['id'])->decodedBody()['post'];

		$favourites->resetCounts();
		$list = $this->app->handle(new Request(
			'GET',
			MastodonApiConfig::DEFAULT_PREFIX . '/conversations',
			userId: 'alice',
			scopes: ['read:conversations'],
		));
		self::assertSame(200, $list->status, $list->body);
		$entities = $list->decodedBody();
		self::assertCount(2, $entities);
		$lastIds = array_column(array_column($entities, 'last_status'), 'id');
		sort($lastIds);
		$expected = [$replyB['id'], $replyC['id']];
		sort($expected);
		self::assertSame($expected, $lastIds);
		self::assertSame(0, $favourites->countForPostCalls, 'conversation presentation must not count favourites per thread');
		self::assertSame(1, $favourites->countsForPostsCalls, 'conversation last statuses must present in one batch');
	}

	private function post(
		string $content,
		string $visibility,
		string $authorId = 'alice',
		array $recipientIds = [],
		?string $inReplyToId = null,
	): Response {
		return $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'visibility' => $visibility,
				'recipient_ids' => $recipientIds,
				'in_reply_to_id' => $inReplyToId,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));
	}
}
