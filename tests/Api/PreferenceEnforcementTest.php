<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_column;
use function bin2hex;
use function getimagesizefromstring;
use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefill;
use function imagepng;
use function imagedestroy;
use function is_array;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function random_bytes;

use const JSON_THROW_ON_ERROR;

/**
 * The read-path half of the account preferences: `hide_counts`, `hide_ai`
 * and the media choice must change what each viewer actually receives, on
 * both the native and the Mastodon projections, and only for that viewer.
 *
 * Counts stay hidden for every signed-in reader until they explicitly turn
 * them on — that is the stored default, not a test artefact — so anonymous
 * readers are the control group that keeps the real numbers.
 */
final class PreferenceEnforcementTest extends TestCase
{
	private Application $app;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryBlobStore $blobs;

	protected function setUp(): void
	{
		$this->attachments = new InMemoryAttachmentRepository();
		$this->blobs = new InMemoryBlobStore();
		$this->app = Application::inMemory(
			clock: new FrozenClock(Time::parse('2026-11-11T10:00:00Z')),
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'mastodon.api' => 'true',
			]]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol']),
			attachmentRepository: $this->attachments,
			blobStore: $this->blobs,
		);
	}

	public function testCountsHideForSignedInReadersAndStayRealForAnonymous(): void
	{
		$postId = $this->createPost('alice', 'counted post');
		$favourited = $this->mastodon('POST', '/statuses/' . $postId . '/favourite', userId: 'bob', scopes: ['write:favourites']);
		self::assertSame(200, $favourited->status, $favourited->body);

		// The default is hidden: every signed-in reader sees zeroed counters
		// while their own viewer state stays truthful.
		$carolView = $this->get('/api/v1/posts/' . $postId, 'carol')->decodedBody()['post'];
		self::assertSame(0, $carolView['interactions']['favourites_count']);
		self::assertFalse($carolView['interactions']['viewer']['favourited']);

		$anonymous = $this->get('/api/v1/posts/' . $postId, null)->decodedBody()['post'];
		self::assertSame(1, $anonymous['interactions']['favourites_count']);

		// Bob did favourite, so his viewer flag is true even while the count
		// he sees is zeroed.
		$bobView = $this->get('/api/v1/posts/' . $postId, 'bob')->decodedBody()['post'];
		self::assertSame(0, $bobView['interactions']['favourites_count']);
		self::assertTrue($bobView['interactions']['viewer']['favourited']);

		// Turning the switch on reveals the real count to that reader only.
		$this->putPreferences('carol', ['hide_counts' => false]);
		$revealed = $this->get('/api/v1/posts/' . $postId, 'carol')->decodedBody()['post'];
		self::assertSame(1, $revealed['interactions']['favourites_count']);

		// The Mastodon projection follows the same rule.
		$hidden = $this->mastodon('GET', '/statuses/' . $postId, userId: 'bob');
		self::assertSame(0, $hidden->decodedBody()['favourites_count']);
		$shown = $this->mastodon('GET', '/statuses/' . $postId, userId: 'carol');
		self::assertSame(1, $shown->decodedBody()['favourites_count']);
		$anonymousStatus = $this->mastodon('GET', '/statuses/' . $postId, userId: null);
		self::assertSame(1, $anonymousStatus->decodedBody()['favourites_count']);
	}

	public function testAiTaggedPostsAreHiddenOnlyForReadersWhoAsk(): void
	{
		$aiPost = $this->createPost('alice', 'a #AIArt piece');
		$bareAi = $this->createPost('alice', 'discussing #ai itself');
		$plain = $this->createPost('alice', 'an ordinary post');

		$this->putPreferences('carol', ['hide_ai' => true]);

		// Native timeline: the labelled post is gone for carol, the `#ai`-only
		// post stays because that tag never counts as a label.
		$carolIds = $this->timelineIds('/api/v1/timelines/public', 'carol');
		self::assertNotContains($aiPost, $carolIds);
		self::assertContains($bareAi, $carolIds);
		self::assertContains($plain, $carolIds);

		// For bob the post stays and carries the label.
		$bobIds = $this->timelineIds('/api/v1/timelines/public', 'bob');
		self::assertContains($aiPost, $bobIds);
		$bobRow = $this->timelineRow('/api/v1/timelines/public', 'bob', $aiPost);
		self::assertTrue($bobRow['ai_generated']);
		$bareRow = $this->timelineRow('/api/v1/timelines/public', 'bob', $bareAi);
		self::assertFalse($bareRow['ai_generated']);

		// Detail reads fail closed for the hiding reader, like a keyword hide.
		self::assertSame(404, $this->get('/api/v1/posts/' . $aiPost, 'carol')->status);
		self::assertSame(200, $this->get('/api/v1/posts/' . $aiPost, 'bob')->status);
		self::assertSame(200, $this->get('/api/v1/posts/' . $aiPost, null)->status);

		// The Mastodon projection filters lists and 404s the single status.
		$carolStatuses = $this->mastodonStatuses('carol');
		self::assertNotContains($aiPost, $carolStatuses);
		self::assertContains($bareAi, $carolStatuses);

		$bobStatus = $this->mastodon('GET', '/statuses/' . $aiPost, userId: 'bob')->decodedBody();
		self::assertTrue($bobStatus['ai_generated']);
		self::assertSame(404, $this->mastodon('GET', '/statuses/' . $aiPost, userId: 'carol')->status);
		self::assertSame(200, $this->mastodon('GET', '/statuses/' . $aiPost, userId: null)->status);
	}

	public function testTheMediaChoiceGovernsSensitiveAttachmentsPerViewer(): void
	{
		$attachmentId = $this->uploadPng('alice');
		$postId = $this->createPost('alice', 'spoiler ahead', contentWarning: 'spoilers', attachmentIds: [$attachmentId]);

		// The instance default is `default`: the client blurs, the bytes stay.
		$carolDefault = $this->get('/api/v1/posts/' . $postId, 'carol')->decodedBody()['post'];
		self::assertTrue($carolDefault['attachments'][0]['media_blurred']);
		self::assertNotNull($carolDefault['attachments'][0]['url']);

		$anonymous = $this->get('/api/v1/posts/' . $postId, null)->decodedBody()['post'];
		self::assertTrue($anonymous['attachments'][0]['media_blurred']);

		// `hide_all` withholds the URLs entirely so nothing can be drawn.
		$this->putPreferences('carol', ['expand_media' => 'hide_all']);
		$hidden = $this->get('/api/v1/posts/' . $postId, 'carol')->decodedBody()['post'];
		self::assertTrue($hidden['attachments'][0]['media_hidden']);
		self::assertNull($hidden['attachments'][0]['url']);
		self::assertNull($hidden['attachments'][0]['thumbnail_url']);

		// `show_all` leaves the payload untouched.
		$this->putPreferences('carol', ['expand_media' => 'show_all']);
		$shown = $this->get('/api/v1/posts/' . $postId, 'carol')->decodedBody()['post'];
		self::assertArrayNotHasKey('media_hidden', $shown['attachments'][0]);
		self::assertArrayNotHasKey('media_blurred', $shown['attachments'][0]);
		self::assertNotNull($shown['attachments'][0]['url']);

		// Non-sensitive posts are never governed by the media choice.
		$plainId = $this->createPost('alice', 'no warning here', attachmentIds: [$this->uploadPng('alice')]);
		$this->putPreferences('carol', ['expand_media' => 'hide_all']);
		$plain = $this->get('/api/v1/posts/' . $plainId, 'carol')->decodedBody()['post'];
		self::assertArrayNotHasKey('media_hidden', $plain['attachments'][0]);
		self::assertNotNull($plain['attachments'][0]['url']);

		// On the Mastodon projection `hide_all` drops the attachment list of a
		// sensitive status; the other policies keep it for the client to blur.
		$this->putPreferences('carol', ['expand_media' => 'hide_all']);
		$hiddenStatus = $this->mastodon('GET', '/statuses/' . $postId, userId: 'carol')->decodedBody();
		self::assertTrue($hiddenStatus['sensitive']);
		self::assertSame([], $hiddenStatus['media_attachments']);

		$this->putPreferences('carol', ['expand_media' => 'show_all']);
		$shownStatus = $this->mastodon('GET', '/statuses/' . $postId, userId: 'carol')->decodedBody();
		self::assertCount(1, $shownStatus['media_attachments']);

		$anonymousStatus = $this->mastodon('GET', '/statuses/' . $postId, userId: null)->decodedBody();
		self::assertCount(1, $anonymousStatus['media_attachments']);
	}

	/**
	 * @return list<string>
	 */
	private function timelineIds(string $path, ?string $userId): array
	{
		$response = $this->get($path, $userId);
		self::assertSame(200, $response->status, $response->body);

		return array_column($response->decodedBody()['posts'], 'id');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function timelineRow(string $path, ?string $userId, string $postId): array
	{
		$response = $this->get($path, $userId);
		self::assertSame(200, $response->status, $response->body);

		foreach ($response->decodedBody()['posts'] as $row) {
			if (is_array($row) && ($row['id'] ?? null) === $postId) {
				return $row;
			}
		}

		self::fail('The post is missing from the timeline.');
	}

	/**
	 * @return list<string>
	 */
	private function mastodonStatuses(?string $userId): array
	{
		$response = $this->mastodon('GET', '/timelines/public', userId: $userId);
		self::assertSame(200, $response->status, $response->body);

		return array_column($response->decodedBody(), 'id');
	}

	private function createPost(
		string $userId,
		string $content,
		?string $contentWarning = null,
		array $attachmentIds = [],
	): string {
		$body = ['content' => $content, 'visibility' => 'public'];
		if ($contentWarning !== null) {
			$body['content_warning'] = $contentWarning;
		}
		if ($attachmentIds !== []) {
			$body['attachment_ids'] = $attachmentIds;
		}

		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
		self::assertSame(201, $response->status, $response->body);

		return $response->decodedBody()['post']['id'];
	}

	private function uploadPng(string $userId): string
	{
		$boundary = '----AlohaSocial' . bin2hex(random_bytes(8));
		$body = '--' . $boundary . "\r\n"
			. "Content-Disposition: form-data; name=\"file\"; filename=\"upload.png\"\r\n"
			. "Content-Type: image/png\r\n\r\n"
			. $this->png() . "\r\n"
			. '--' . $boundary . "--\r\n";

		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/media',
			headers: ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
			body: $body,
			userId: $userId,
		));
		self::assertSame(201, $response->status, $response->body);

		return $response->decodedBody()['attachment']['id'];
	}

	private function png(): string
	{
		$image = imagecreatetruecolor(32, 32);
		self::assertNotFalse($image);
		$color = imagecolorallocate($image, 20, 120, 200);
		imagefill($image, 0, 0, $color);

		ob_start();
		imagepng($image);
		$bytes = ob_get_clean();
		imagedestroy($image);

		self::assertIsString($bytes);
		self::assertNotFalse(getimagesizefromstring($bytes));

		return $bytes;
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function putPreferences(string $userId, array $body): void
	{
		$response = $this->app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/preferences',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($body, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
		self::assertSame(200, $response->status, $response->body);
	}

	private function get(string $path, ?string $userId): Response
	{
		return $this->app->handle(new Request(
			method: 'GET',
			path: $path,
			userId: $userId,
		));
	}

	/**
	 * @param array<string, mixed>|string|null $body
	 * @param list<string>                    $scopes
	 */
	private function mastodon(
		string $method,
		string $suffix,
		array|string|null $body = null,
		?string $userId = 'carol',
		array $scopes = ['read', 'write'],
	): Response {
		return $this->app->handle(new Request(
			method: $method,
			path: MastodonApiConfig::DEFAULT_PREFIX . $suffix,
			headers: $body === null ? [] : ['Content-Type' => 'application/x-www-form-urlencoded'],
			body: is_array($body) ? http_build_query($body) : (string) $body,
			userId: $userId,
			scopes: $scopes,
		));
	}
}
