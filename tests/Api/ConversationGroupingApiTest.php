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
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * `GET /api/v1/timelines/home?grouped=1`
 *
 * Grouped mode is opt-in: the default chronological page is unchanged, and
 * the grouped page collapses verified conversations onto their newest
 * visible member with canonical parent context, participants and a bounded
 * reply list. Pagination cursors still describe the raw scanned entries.
 */
final class ConversationGroupingApiTest extends TestCase
{
	private Application $app;

	protected function setUp(): void
	{
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
		);
	}

	public function testGroupedModeCollapsesRepliesIntoTheirConversation(): void
	{
		$root = $this->createPost('alice', 'conversation root');
		$rootId = $root->decodedBody()['post']['id'];
		$this->createPost('alice', 'first reply', $rootId);
		$this->createPost('bob', 'second reply', $rootId);
		$this->createPost('carol', 'unrelated post');

		$response = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			query: ['grouped' => '1', 'hide_replies' => '0'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		$posts = $response->decodedBody()['posts'];

		// alice follows nobody here, so only her own posts and direct
		// recipients' content appear; bob's reply is absent from her feed.
		// Her own replies collapse under the newest one.
		$anchor = null;
		foreach ($posts as $post) {
			if (isset($post['conversation'])) {
				$anchor = $post;
			}
		}
		self::assertNotNull($anchor);
		self::assertSame('first reply', $anchor['content']);

		$conversation = $anchor['conversation'];
		self::assertSame($rootId, $conversation['root_ref']);
		self::assertTrue($conversation['root_verified']);
		self::assertSame('conversation root', $conversation['root']['content']);
		self::assertSame('alice', $conversation['root']['author_id']);
		self::assertContains('alice', $conversation['participants']);
		self::assertSame([], $conversation['replies']);
		self::assertSame(0, $conversation['collapsed_count']);
	}

	public function testChronologicalModeIsUnchangedWithoutTheFlag(): void
	{
		$root = $this->createPost('alice', 'conversation root');
		$rootId = $root->decodedBody()['post']['id'];
		$this->createPost('alice', 'a reply', $rootId);

		$response = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			query: ['hide_replies' => '0'],
			userId: 'alice',
		));

		self::assertSame(200, $response->status);
		foreach ($response->decodedBody()['posts'] as $post) {
			self::assertArrayNotHasKey('conversation', $post);
		}
	}

	public function testGroupedModeFetchesRepliesEvenWhenThePreferenceHidesThem(): void
	{
		$root = $this->createPost('alice', 'conversation root');
		$rootId = $root->decodedBody()['post']['id'];
		$this->createPost('alice', 'hidden-by-default reply', $rootId);

		$chronological = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			userId: 'alice',
		));
		self::assertSame(['conversation root'], array_column(
			$chronological->decodedBody()['posts'],
			'content',
		));

		$grouped = $this->app->handle(new Request(
			'GET',
			'/api/v1/timelines/home',
			query: ['grouped' => '1'],
			userId: 'alice',
		));
		$posts = $grouped->decodedBody()['posts'];
		self::assertCount(2, $posts);
		// Both posts share the frozen clock's second, so the anchor is found
		// by its conversation payload rather than by position.
		$anchor = null;
		foreach ($posts as $post) {
			if (isset($post['conversation'])) {
				$anchor = $post;
			}
		}
		self::assertNotNull($anchor);
		self::assertSame('hidden-by-default reply', $anchor['content']);
		self::assertSame($rootId, $anchor['conversation']['root_ref']);
	}

	private function createPost(string $authorId, string $content, ?string $inReplyToId = null): Response
	{
		return $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => $content,
				'in_reply_to_id' => $inReplyToId,
			], JSON_THROW_ON_ERROR),
			userId: $authorId,
		));
	}
}
