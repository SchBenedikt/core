<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRevisionRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function is_dir;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/posts/{id}/history` and `/source` through the real kernel.
 *
 * History is a read of stored revisions gated by the same visibility rule as
 * the detail route; source is the author's own editable text. Both answers —
 * including the 404s — are HTTP behaviour, so they are asserted at the
 * boundary the clients actually see.
 */
final class PostHistorySourceTest extends TestCase
{
	private string $directory;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryPostRevisionRepository $revisions;

	private Application $app;

	protected function setUp(): void
	{
		$this->directory = sys_get_temp_dir() . '/alohasocial-history-' . bin2hex(random_bytes(8));
		mkdir($this->directory, 0o770, true);
		$this->attachments = new InMemoryAttachmentRepository();
		$this->revisions = new InMemoryPostRevisionRepository();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			attachmentRepository: $this->attachments,
			blobStore: new LocalBlobStore($this->directory),
			postRevisions: $this->revisions,
		);
	}

	protected function tearDown(): void
	{
		$this->remove($this->directory);
	}

	public function testANeverEditedPostAnswersWithItsOneCurrentVersion(): void
	{
		$post = $this->createPost('alice', 'first');

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/history');

		self::assertSame(200, $response->status);
		$history = $response->decodedBody()['history'];
		self::assertCount(1, $history);
		self::assertSame(1, $history[0]['revision']);
		self::assertSame('first', $history[0]['content']);
		self::assertTrue($history[0]['current']);
		self::assertSame([], $history[0]['media_attachments']);
	}

	public function testHistoryListsEveryVersionOldestFirstAndEndsWithTheLiveOne(): void
	{
		$post = $this->createPost('alice', 'first', ['content_warning' => 'cw one']);
		$this->patch($post['id'], ['content' => 'second']);
		$this->patch($post['id'], ['content' => 'third', 'content_warning' => null]);

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/history');

		self::assertSame(200, $response->status);
		$history = $response->decodedBody()['history'];
		self::assertCount(3, $history);

		self::assertSame([1, 2, 3], array_column($history, 'revision'));
		self::assertSame(['first', 'second', 'third'], array_column($history, 'content'));
		self::assertSame([false, false, true], array_column($history, 'current'));
		self::assertSame('cw one', $history[0]['content_warning']);
		self::assertNull($history[2]['content_warning']);
	}

	public function testEachRevisionKeepsTheAttachmentsItHad(): void
	{
		$attachment = $this->storeAttachment('att-1', 'first picture');
		$post = $this->createPost('alice', 'with media', ['attachment_ids' => [$attachment->id]]);
		$this->patch($post['id'], ['attachment_ids' => []]);

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/history');

		self::assertSame(200, $response->status);
		$history = $response->decodedBody()['history'];
		self::assertCount(2, $history);

		self::assertSame([$attachment->id], $history[0]['attachment_ids']);
		self::assertCount(1, $history[0]['media_attachments']);
		self::assertSame($attachment->id, $history[0]['media_attachments'][0]['id']);
		self::assertSame('first picture', $history[0]['media_attachments'][0]['alt_text']);

		self::assertSame([], $history[1]['attachment_ids']);
		self::assertSame([], $history[1]['media_attachments']);
	}

	public function testARestrictedPostHistoryIs404ForWhoMayNotReadIt(): void
	{
		$post = $this->createPost('alice', 'followers only', ['visibility' => 'followers']);
		$this->patch($post['id'], ['content' => 'still followers only']);

		self::assertSame(404, $this->get('/api/v1/posts/' . $post['id'] . '/history')->status);
		self::assertSame(404, $this->get(
			'/api/v1/posts/' . $post['id'] . '/history',
			userId: 'bob',
		)->status);
		self::assertSame(200, $this->get(
			'/api/v1/posts/' . $post['id'] . '/history',
			userId: 'alice',
		)->status);
	}

	public function testADeletedPostHasNoHistory(): void
	{
		$post = $this->createPost('alice', 'gone soon');
		$this->app->handle(new Request('DELETE', '/api/v1/posts/' . $post['id'], userId: 'alice'));

		self::assertSame(404, $this->get('/api/v1/posts/' . $post['id'] . '/history')->status);
	}

	public function testTheAuthorReadsTheSourceWithTextAndSpoiler(): void
	{
		$post = $this->createPost('alice', 'the <b>source</b>', ['content_warning' => 'careful']);

		$response = $this->get('/api/v1/posts/' . $post['id'] . '/source', userId: 'alice');

		self::assertSame(200, $response->status);
		$source = $response->decodedBody()['source'];
		self::assertSame($post['id'], $source['id']);
		self::assertSame('the <b>source</b>', $source['text']);
		self::assertSame('careful', $source['spoiler_text']);
	}

	public function testTheSourceIs404ForEverybodyElse(): void
	{
		$post = $this->createPost('alice', 'private words', ['visibility' => 'public']);

		self::assertSame(404, $this->get('/api/v1/posts/' . $post['id'] . '/source')->status);
		self::assertSame(404, $this->get(
			'/api/v1/posts/' . $post['id'] . '/source',
			userId: 'bob',
		)->status);
	}

	public function testASourceOfADeletedPostIs404(): void
	{
		$post = $this->createPost('alice', 'gone');
		$this->app->handle(new Request('DELETE', '/api/v1/posts/' . $post['id'], userId: 'alice'));

		self::assertSame(404, $this->get('/api/v1/posts/' . $post['id'] . '/source', userId: 'alice')->status);
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function createPost(string $authorId, string $content, array $overrides = []): array
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => $content] + $overrides, JSON_THROW_ON_ERROR),
			userId: $authorId,
		));

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));

		return $response->decodedBody()['post'];
	}

	private function patch(string $postId, array $body): Response
	{
		$response = $this->app->handle(new Request(
			method: 'PATCH',
			path: '/api/v1/posts/' . $postId,
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));

		return $response;
	}

	private function get(string $path, ?string $userId = null): Response
	{
		return $this->app->handle(new Request('GET', $path, userId: $userId));
	}

	private function storeAttachment(string $id, string $altText): Attachment
	{
		$attachment = new Attachment(
			id: $id,
			ownerId: 'alice',
			storageKey: 'media/' . $id . '/original.png',
			thumbnailKey: 'media/' . $id . '/thumbnail.png',
			mimeType: 'image/png',
			width: 10,
			height: 10,
			byteSize: 100,
			altText: $altText,
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
		);
		$this->attachments->insert($attachment);

		return $attachment;
	}

	private function remove(string $path): void
	{
		if (!is_dir($path)) {
			return;
		}

		foreach (scandir($path) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}

			$full = $path . '/' . $entry;
			if (is_dir($full)) {
				$this->remove($full);
			} else {
				unlink($full);
			}
		}

		rmdir($path);
	}
}
