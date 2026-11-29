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
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Team\TeamRole;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_column;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * The team-account and photo-tag surface under `/api/v1`.
 *
 * Covers `GET /teams`, the `post_as` composer parameter, `compose/tag`,
 * `compose/tag/untagme` and `accounts/{id}/tagged` against the real kernel:
 * membership is checked at write time, strangers get the same 404 an unknown
 * post gets, and the tagged read goes through the ordinary visibility check.
 */
final class TeamAndTagApiTest extends TestCase
{
	private Application $app;

	private InMemoryAttachmentRepository $attachments;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->attachments = new InMemoryAttachmentRepository();
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave']),
			attachmentRepository: $this->attachments,
		);
	}

	public function testTeamsListsOnlyTheTeamsTheViewerMayPostAs(): void
	{
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/teams'))->status);
		self::assertSame([], $this->app->handle(new Request('GET', '/api/v1/teams', userId: 'alice'))
			->decodedBody()['teams']);

		$this->app->teams?->createTeam('alice', 'team-alpha', 'Alpha Team');
		$this->app->teams?->addMember('alice', 'team-alpha', 'bob', TeamRole::Member);

		$alice = $this->app->handle(new Request('GET', '/api/v1/teams', userId: 'alice'))->decodedBody()['teams'];
		self::assertSame(['team-alpha'], array_column($alice, 'id'));
		self::assertSame('Alpha Team', $alice[0]['display_name']);

		$bob = $this->app->handle(new Request('GET', '/api/v1/teams', userId: 'bob'))->decodedBody()['teams'];
		self::assertSame(['team-alpha'], array_column($bob, 'id'));

		self::assertSame([], $this->app->handle(new Request('GET', '/api/v1/teams', userId: 'carol'))
			->decodedBody()['teams']);
	}

	public function testPostAsPublishesUnderTheTeamAndRecordsTheWriter(): void
	{
		$this->app->teams?->createTeam('alice', 'team-alpha', 'Alpha Team');

		$response = $this->post('/api/v1/posts', 'alice', [
			'content' => 'hello from the team',
			'post_as' => 'team-alpha',
		]);

		self::assertSame(201, $response->status, $response->body);
		$post = $response->decodedBody()['post'];
		self::assertSame('team-alpha', $post['author_id']);

		$delegation = $this->app->teams?->delegationForPost($post['id']);
		self::assertNotNull($delegation);
		self::assertSame('team-alpha', $delegation->teamId);
		self::assertSame('alice', $delegation->userId);
	}

	public function testPostAsAnswersTheSame404ForUnknownAndForeignTeams(): void
	{
		$this->app->teams?->createTeam('alice', 'team-alpha', 'Alpha Team');

		$unknown = $this->post('/api/v1/posts', 'alice', [
			'content' => 'as nobody',
			'post_as' => 'team-missing',
		]);
		self::assertSame(404, $unknown->status);

		$foreign = $this->post('/api/v1/posts', 'carol', [
			'content' => 'as a stranger',
			'post_as' => 'team-alpha',
		]);
		self::assertSame(404, $foreign->status);
		self::assertSame($unknown->decodedBody(), $foreign->decodedBody());
	}

	public function testARevokedMemberCanNoLongerPostAs(): void
	{
		$this->app->teams?->createTeam('alice', 'team-alpha', 'Alpha Team');
		$this->app->teams?->addMember('alice', 'team-alpha', 'bob', TeamRole::Member);
		$this->app->teams?->revokeMember('alice', 'team-alpha', 'bob');

		$response = $this->post('/api/v1/posts', 'bob', [
			'content' => 'after the revoke',
			'post_as' => 'team-alpha',
		]);

		self::assertSame(404, $response->status);
	}

	public function testComposeTagReplacesTheWholeList(): void
	{
		$postId = $this->photoPost('alice');

		$tagged = $this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $postId,
			'accounts' => ['bob', 'carol'],
		]);
		self::assertSame(200, $tagged->status, $tagged->body);
		self::assertSame(['bob', 'carol'], array_column($tagged->decodedBody()['tagged_people'], 'subject'));

		// The list is whole: dropping carol untags her.
		$again = $this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $postId,
			'accounts' => ['bob'],
		]);
		self::assertSame(200, $again->status, $again->body);
		self::assertSame(['bob'], array_column($again->decodedBody()['tagged_people'], 'subject'));
	}

	public function testComposeTagHidesStrangersAndRejectsUnusablePosts(): void
	{
		$postId = $this->photoPost('alice');
		$textPost = $this->post('/api/v1/posts', 'alice', ['content' => 'no picture here'])->decodedBody()['post']['id'];

		$stranger = $this->post('/api/v1/compose/tag', 'bob', [
			'status_id' => $postId,
			'accounts' => ['carol'],
		]);
		self::assertSame(404, $stranger->status);

		$missing = $this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => 'no-such-post',
			'accounts' => ['bob'],
		]);
		self::assertSame(404, $missing->status);
		self::assertSame($stranger->decodedBody(), $missing->decodedBody());

		$noPicture = $this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $textPost,
			'accounts' => ['bob'],
		]);
		self::assertSame(422, $noPicture->status);

		$tooMany = $this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $postId,
			'accounts' => array_fill(0, 21, 'bob'),
		]);
		self::assertSame(422, $tooMany->status);
	}

	public function testUntagMeLeavesOnlyTheViewersOwnName(): void
	{
		$postId = $this->photoPost('alice');
		$this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $postId,
			'accounts' => ['bob', 'carol'],
		]);

		$untagged = $this->post('/api/v1/compose/tag/untagme', 'bob', ['status_id' => $postId]);
		self::assertSame(200, $untagged->status, $untagged->body);
		self::assertTrue($untagged->decodedBody()['untagged']);

		$again = $this->post('/api/v1/compose/tag/untagme', 'bob', ['status_id' => $postId]);
		self::assertFalse($again->decodedBody()['untagged']);

		$remaining = array_column(
			$this->app->photoTags?->tagsForPost($postId) ?? [],
			'subject',
		);
		self::assertSame(['carol'], $remaining);
	}

	public function testTaggedReadsOnlyWhatTheViewerMaySee(): void
	{
		$publicPost = $this->photoPost('alice');
		$this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $publicPost,
			'accounts' => ['bob'],
		]);

		$followersPost = $this->photoPost('alice', Visibility::Followers);
		$this->post('/api/v1/compose/tag', 'alice', [
			'status_id' => $followersPost,
			'accounts' => ['bob'],
		]);

		// Alice wrote both, so she sees both. Tag rows share the frozen
		// timestamp, so the page order is the post-id tiebreak, not creation
		// order — compare as a set.
		$alice = $this->app->handle(new Request('GET', '/api/v1/accounts/bob/tagged', userId: 'alice'));
		self::assertSame(200, $alice->status, $alice->body);
		$aliceIds = array_column($alice->decodedBody()['posts'], 'id');
		sort($aliceIds);
		$expected = [$followersPost, $publicPost];
		sort($expected);
		self::assertSame($expected, $aliceIds);
		self::assertNull($alice->decodedBody()['next_before']);

		// Bob is named in both but may read only the public one.
		$bob = $this->app->handle(new Request('GET', '/api/v1/accounts/bob/tagged', userId: 'bob'));
		self::assertSame([$publicPost], array_column($bob->decodedBody()['posts'], 'id'));

		// Anonymous callers never reach the route.
		self::assertSame(401, $this->app->handle(new Request('GET', '/api/v1/accounts/bob/tagged'))->status);
	}

	public function testTaggedAnswers404ForAnAccountTheInstanceCannotPlace(): void
	{
		$response = $this->app->handle(new Request('GET', '/api/v1/accounts/nobody/tagged', userId: 'alice'));
		self::assertSame(404, $response->status);
	}

	/**
	 * A photo post by alice: a seeded image attachment plus a real create.
	 */
	private function photoPost(string $authorId, Visibility $visibility = Visibility::Public): string
	{
		static $sequence = 0;
		$sequence++;

		$attachmentId = 'media-' . $authorId . '-' . $sequence;
		$this->attachments->insert(new Attachment(
			id: $attachmentId,
			ownerId: $authorId,
			storageKey: 'blobs/' . $attachmentId,
			thumbnailKey: 'blobs/' . $attachmentId . '-thumb',
			mimeType: 'image/jpeg',
			width: 64,
			height: 64,
			byteSize: 1024,
			altText: 'A photo',
			createdAt: $this->clock->now(),
		));

		$response = $this->post('/api/v1/posts', $authorId, [
			'content' => 'a photo',
			'visibility' => $visibility->value,
			'attachment_ids' => [$attachmentId],
		]);
		self::assertSame(201, $response->status, $response->body);

		return $response->decodedBody()['post']['id'];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function post(string $path, string $userId, array $payload): Response
	{
		return $this->app->handle(new Request(
			method: 'POST',
			path: $path,
			headers: ['Content-Type' => 'application/json'],
			body: json_encode($payload, JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}
}
