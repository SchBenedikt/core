<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\EmptyInboxResolver;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\MentionResolver;
use AlohaSocial\Core\Domain\Federation\MentionTarget;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Tagging\InMemoryPhotoTagRepository;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\PhotoTagService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

final class PhotoTagServiceTest extends TestCase
{
	private FrozenClock $clock;

	private InMemoryPostRepository $posts;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryPhotoTagRepository $tags;

	private InMemoryActorDirectory $actors;

	private ArrayConfig $config;

	private ?MentionResolver $mentionResolver = null;

	private ?NotificationService $notifications = null;

	private InMemoryJobQueue $queue;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->posts = new InMemoryPostRepository();
		$this->attachments = new InMemoryAttachmentRepository($this->posts);
		$this->tags = new InMemoryPhotoTagRepository();
		$this->actors = new InMemoryActorDirectory(['alice', 'bob', 'carol', 'dave']);
		$this->config = new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example'],
		]);
	}

	public function testTheAuthorNamesPeopleInAPhotoPost(): void
	{
		$postId = $this->photoPost('alice', 'post-1');

		$tags = $this->service()->setTags($postId, 'alice', ['bob', 'carol']);

		self::assertCount(2, $tags);
		self::assertSame(
			['bob', 'carol'],
			array_map(static fn ($tag) => $tag->subject, $tags),
		);
		self::assertSame('bob', $tags[0]->localId);
		self::assertSame('https://social.example/@bob', $tags[0]->actorId);
		self::assertSame('alice', $tags[0]->taggedBy);
		self::assertCount(2, $this->tags->tagsForPost($postId));
	}

	public function testTheTagListIsWholeSoResendingIsANoOp(): void
	{
		$postId = $this->photoPost('alice', 'post-1');
		$service = $this->service();

		$service->setTags($postId, 'alice', ['bob', 'carol']);
		$service->setTags($postId, 'alice', ['carol', 'dave']);

		self::assertSame(
			['carol', 'dave'],
			array_map(static fn ($tag) => $tag->subject, $this->tags->tagsForPost($postId)),
		);
	}

	public function testUnknownHandlesAreDroppedNotFatal(): void
	{
		$postId = $this->photoPost('alice', 'post-1');

		$tags = $this->service()->setTags($postId, 'alice', ['bob', 'mallory', '@carol@remote.example']);

		// 'mallory' is not a local actor and '@carol@remote.example' has no
		// resolver here, so only the two known locals remain.
		self::assertSame(['bob'], array_map(static fn ($tag) => $tag->subject, $tags));
	}

	public function testRemoteHandlesResolveThroughTheMentionResolver(): void
	{
		$this->mentionResolver = new class implements MentionResolver {
			public function resolve(string $handle): ?MentionTarget
			{
				return new MentionTarget(
					handle: $handle,
					actorId: 'https://remote.example/users/' . explode('@', $handle)[0],
					inboxUrl: 'https://remote.example/users/' . explode('@', $handle)[0] . '/inbox',
				);
			}
		};

		$postId = $this->photoPost('alice', 'post-1');
		$tags = $this->service()->setTags($postId, 'alice', ['carol@remote.example']);

		self::assertCount(1, $tags);
		self::assertSame('https://remote.example/users/carol', $tags[0]->subject);
		self::assertSame('carol@remote.example', $tags[0]->handle);
		self::assertNull($tags[0]->localId);

		// The "photos of you" read keys on the same subject.
		self::assertSame(
			['post-1'],
			array_map(static fn ($tag) => $tag->postId, $this->service()->taggedTags('https://remote.example/users/carol')),
		);
	}

	public function testOnlyTheAuthorMayWriteTheList(): void
	{
		$postId = $this->photoPost('alice', 'post-1');

		$this->expectException(PostNotFoundException::class);
		$this->service()->setTags($postId, 'bob', ['carol']);
	}

	public function testAMissingOrDeletedPostIsNotFound(): void
	{
		$this->expectException(PostNotFoundException::class);
		$this->service()->setTags('missing', 'alice', ['bob']);
	}

	public function testAPostWithoutAPictureCannotNameAnybody(): void
	{
		$this->posts->insert(new Post(
			id: 'post-text',
			authorId: 'alice',
			content: 'just words',
			visibility: Visibility::Public,
			publishedAt: $this->clock->now(),
		));

		try {
			$this->service()->setTags('post-text', 'alice', ['bob']);
			self::fail('Expected a validation error.');
		} catch (ValidationException $exception) {
			self::assertArrayHasKey('accounts', $exception->fields());
		}
	}

	public function testAVideoOnlyPostCannotNameAnybody(): void
	{
		$this->attachments->insert(new Attachment(
			id: 'media-video',
			ownerId: 'alice',
			storageKey: 'blobs/media-video',
			thumbnailKey: 'blobs/media-video-thumb',
			mimeType: 'video/mp4',
			width: 640,
			height: 360,
			byteSize: 2048,
			altText: null,
			createdAt: $this->clock->now(),
			kind: MediaKind::Video,
		));
		$this->posts->insert(new Post(
			id: 'post-video',
			authorId: 'alice',
			content: '',
			visibility: Visibility::Public,
			publishedAt: $this->clock->now(),
			attachmentIds: ['media-video'],
		));

		$this->expectException(ValidationException::class);
		$this->service()->setTags('post-video', 'alice', ['bob']);
	}

	public function testMoreThanTwentyNamesIsRejected(): void
	{
		$postId = $this->photoPost('alice', 'post-1');
		$handles = [];
		for ($i = 0; $i < PhotoTagService::MAX_TAGS + 1; $i++) {
			$handles[] = 'user' . $i;
		}

		try {
			$this->service()->setTags($postId, 'alice', $handles);
			self::fail('Expected a validation error.');
		} catch (ValidationException $exception) {
			self::assertArrayHasKey('accounts', $exception->fields());
		}
	}

	public function testUntagmeRemovesOnlyYourOwnName(): void
	{
		$postId = $this->photoPost('alice', 'post-1');
		$this->service()->setTags($postId, 'alice', ['bob', 'carol']);

		self::assertFalse($this->service()->untagme($postId, 'dave'));
		self::assertTrue($this->service()->untagme($postId, 'bob'));
		self::assertFalse($this->service()->untagme($postId, 'bob'));
		self::assertSame(['carol'], array_map(static fn ($tag) => $tag->subject, $this->tags->tagsForPost($postId)));
	}

	public function testTheAuthorMayRemoveAnyNameButNobodyElseMay(): void
	{
		$postId = $this->photoPost('alice', 'post-1');
		$this->service()->setTags($postId, 'alice', ['bob', 'carol']);

		self::assertTrue($this->service()->untag($postId, 'bob', 'alice'));

		try {
			$this->service()->untag($postId, 'carol', 'dave');
			self::fail('Expected a not-found answer for a stranger.');
		} catch (PostNotFoundException) {
		}
	}

	public function testTaggedPostsAreFilteredByTheReadersVisibility(): void
	{
		// A followers-only post: only its author may read it here, because the
		// service under test is built without a relationship reader.
		$followersPost = $this->photoPost('alice', 'post-followers', Visibility::Followers);
		$this->service()->setTags($followersPost, 'alice', ['bob']);

		self::assertSame(
			[],
			$this->service()->taggedPosts('bob', 'bob'),
		);
		self::assertSame(
			['post-followers'],
			array_map(static fn (Post $post): string => $post->id, $this->service()->taggedPosts('bob', 'alice')),
		);
	}

	public function testTaggingNotifiesNewlyNamedLocalAccountsOnce(): void
	{
		$this->notifications = new NotificationService(new InMemoryNotificationRepository(), $this->clock);
		$postId = $this->photoPost('alice', 'post-1');
		$service = $this->service();

		$service->setTags($postId, 'alice', ['bob', 'carol']);
		$service->setTags($postId, 'alice', ['bob', 'carol', 'dave']);

		self::assertCount(1, $this->notifications->listFor('bob', 10));
		self::assertCount(1, $this->notifications->listFor('carol', 10));
		self::assertCount(1, $this->notifications->listFor('dave', 10));
		self::assertCount(0, $this->notifications->listFor('alice', 10));
	}

	public function testTaggingResendsAnUpdateToRemoteMentionInboxes(): void
	{
		$this->mentionResolver = new class implements MentionResolver {
			public function resolve(string $handle): ?MentionTarget
			{
				return $handle === 'carol@remote.example'
					? new MentionTarget('carol@remote.example', 'https://remote.example/users/carol', 'https://remote.example/users/carol/inbox')
					: null;
			}
		};
		$postId = $this->photoPost('alice', 'post-1');
		$this->service()->setTags($postId, 'alice', ['carol@remote.example']);

		$jobs = $this->queue->reserve(10, $this->clock->now());
		self::assertCount(1, $jobs);
		self::assertSame('federation.deliver', $jobs[0]->type);
		self::assertSame('https://remote.example/users/carol/inbox', $jobs[0]->payload['inbox']);
		self::assertSame('Update', $jobs[0]->payload['activity']['type']);
	}

	private function service(): PhotoTagService
	{
		$ids = new SequenceIdGenerator('id-');
		$activities = new ActivityFactory($this->config);
		$this->queue = new InMemoryJobQueue($this->clock, new SequenceIdGenerator('job-'));
		$postService = new PostService(
			$this->posts,
			$this->attachments,
			$this->queue,
			new EmptyInboxResolver(),
			$activities,
			$this->clock,
			$ids,
		);

		return new PhotoTagService(
			$this->tags,
			$this->posts,
			$this->attachments,
			$postService,
			$activities,
			$this->clock,
			mentions: $this->mentionResolver,
			localActors: $this->actors,
			notifications: $this->notifications,
		);
	}

	private function photoPost(string $authorId, string $postId, Visibility $visibility = Visibility::Public): string
	{
		$attachmentId = 'media-' . $postId;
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
		$this->posts->insert(new Post(
			id: $postId,
			authorId: $authorId,
			content: 'a photo',
			visibility: $visibility,
			publishedAt: $this->clock->now(),
			attachmentIds: [$attachmentId],
		));

		return $postId;
	}
}
