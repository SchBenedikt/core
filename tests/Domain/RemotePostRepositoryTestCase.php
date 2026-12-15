<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\RemoteDomainCount;
use AlohaSocial\Core\Domain\Federation\RemoteEventMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteEventStatus;
use AlohaSocial\Core\Domain\Federation\RemoteMediaMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePlaceMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both remote-post repositories must satisfy.
 */
abstract class RemotePostRepositoryTestCase extends TestCase
{
	abstract protected function repository(): RemotePostRepository;

	public function testInsertAndFindByActivityId(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));

		$found = $repository->findByActivityId('activity-1');

		self::assertNotNull($found);
		self::assertSame('activity-1', $found->activityId);
		self::assertSame('note-1', $found->objectId);
		self::assertSame('bob', $found->actorId);
		self::assertSame(RemotePostKind::Post, $found->kind);
		self::assertSame('content of activity-1', $found->content);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($found->publishedAt));
		self::assertNull($found->deletedAt);
		self::assertNull($repository->findByActivityId('missing'));
	}

	public function testAllForExportListsEveryRowOldestFirst(): void
	{
		$repository = $this->repository();
		self::assertSame([], $repository->allForExport());

		$repository->insert($this->remote('activity-2', 'note-2', 'bob', '2026-11-11T11:00:00Z'));
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->softDeleteByActivityId('activity-1', 'bob', Time::parse('2026-11-11T12:00:00Z'));

		$all = $repository->allForExport();
		self::assertSame(
			['activity-1', 'activity-2'],
			array_map(static fn (RemotePost $post): string => $post->activityId, $all),
		);
		self::assertNotNull($all[0]->deletedAt);
	}

	public function testUpsertReplacesTheRowAndClearsATombstone(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->softDeleteByActivityId('activity-1', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		$repository->upsert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T12:00:00Z'));

		$found = $repository->findByActivityId('activity-1');
		self::assertNotNull($found);
		self::assertSame('2026-11-11T12:00:00Z', Time::format($found->publishedAt));
		self::assertNull($found->deletedAt);
		self::assertNotNull($repository->findPostByObjectId('note-1'));
	}

	public function testTypedMetadataSurvivesStorage(): void
	{
		$repository = $this->repository();
		$repository->insert(new RemotePost(
			activityId: 'event-activity',
			objectId: 'https://gancio.example/events/1',
			actorId: 'https://gancio.example',
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:00:00Z'),
			objectAuthorId: 'https://gancio.example',
			objectType: RemoteObjectType::Event,
			metadata: new RemoteObjectMetadata(
				title: 'Concert',
				event: new RemoteEventMetadata(
					name: 'Concert',
					startsAt: Time::parse('2026-12-01T18:00:00Z'),
					endsAt: Time::parse('2026-12-01T20:00:00Z'),
					location: 'Town hall',
					participationUrl: 'https://mobilizon.example/events/1/participate',
					status: RemoteEventStatus::Confirmed,
					place: new RemotePlaceMetadata(
						name: 'Town hall',
						address: '1 Main St, Springfield',
						latitude: 52.52,
						longitude: 13.405,
					),
				),
				media: new RemoteMediaMetadata(durationSeconds: 90, sources: ['video/mp4' => 'https://cdn.example/v.mp4']),
				language: 'en',
				emojis: [
					['shortcode' => 'gancio', 'url' => 'https://cdn.example/gancio.png'],
				],
			),
		));

		$found = $repository->findByActivityId('event-activity');

		self::assertNotNull($found);
		self::assertSame(RemoteObjectType::Event, $found->objectType);
		self::assertSame('Concert', $found->metadata?->title);
		self::assertSame('Town hall', $found->metadata?->event?->location);
		self::assertSame('Town hall', $found->metadata?->event?->place?->name);
		self::assertSame('1 Main St, Springfield', $found->metadata?->event?->place?->address);
		self::assertSame(52.52, $found->metadata?->event?->place?->latitude);
		self::assertSame(13.405, $found->metadata?->event?->place?->longitude);
		self::assertSame(RemoteEventStatus::Confirmed, $found->metadata?->event?->status);
		self::assertSame('2026-12-01T18:00:00Z', Time::format($found->metadata->event->startsAt));
		self::assertSame(90, $found->metadata?->media?->durationSeconds);
		self::assertSame(['video/mp4' => 'https://cdn.example/v.mp4'], $found->metadata?->media?->sources);
		self::assertSame('en', $found->metadata?->language);
		self::assertSame(
			[['shortcode' => 'gancio', 'url' => 'https://cdn.example/gancio.png']],
			$found->metadata?->emojis,
		);
	}

	public function testAPostWithoutMetadataStaysANote(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));

		$found = $repository->findByActivityId('activity-1');

		self::assertNotNull($found);
		self::assertSame(RemoteObjectType::Note, $found->objectType);
		self::assertNull($found->metadata);
	}

	public function testCountsDistinctDomainsFromLiveRemoteActors(): void
	{
		$repository = $this->repository();
		self::assertInstanceOf(RemoteDomainCount::class, $repository);

		$repository->insert($this->remote('one', 'note-1', 'https://one.example/users/bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('two', 'note-2', 'https://one.example/users/carol', '2026-11-11T10:01:00Z'));
		$repository->insert($this->remote('three', 'note-3', 'https://two.example/users/dave', '2026-11-11T10:02:00Z'));
		$repository->softDeleteByActivityId(
			'three',
			'https://two.example/users/dave',
			Time::parse('2026-11-11T11:00:00Z'),
		);

		self::assertSame(1, $repository->remoteDomainCount());
	}

	public function testActivityIdIsUnique(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));

		$this->expectException(DatabaseException::class);

		$repository->insert($this->remote('activity-1', 'note-2', 'bob', '2026-11-11T10:01:00Z'));
	}

	public function testFindPostByObjectIdIgnoresBoostsAndDeletedPosts(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote(
			'boost-1',
			'note-1',
			'carol',
			'2026-11-11T10:01:00Z',
			RemotePostKind::Boost,
		));

		self::assertSame('post-1', $repository->findPostByObjectId('note-1')?->activityId);

		$repository->softDeleteByActivityId('post-1', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		self::assertNull($repository->findPostByObjectId('note-1'));
		self::assertNotNull($repository->findByActivityId('post-1'));
	}

	public function testFindPostsByObjectIdsMatchesTheSingleLookup(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('post-2', 'note-2', 'carol', '2026-11-11T10:01:00Z'));
		$repository->insert($this->remote(
			'boost-1',
			'note-3',
			'carol',
			'2026-11-11T10:02:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote('post-4', 'note-4', 'bob', '2026-11-11T10:03:00Z'));
		$repository->softDeleteByActivityId('post-4', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		$posts = $repository->findPostsByObjectIds(['note-1', 'note-2', 'note-3', 'note-4', 'note-5', '']);

		self::assertEqualsCanonicalizing(['note-1', 'note-2'], array_keys($posts));
		self::assertSame('post-1', $posts['note-1']->activityId);
		self::assertSame('post-2', $posts['note-2']->activityId);
		self::assertSame($repository->findPostByObjectId('note-1')?->activityId, $posts['note-1']->activityId);
		self::assertSame($repository->findPostByObjectId('note-2')?->activityId, $posts['note-2']->activityId);
		self::assertSame([], $repository->findPostsByObjectIds([]));
	}

	public function testSoftDeleteByActivityIsActorScopedAndIdempotent(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));

		self::assertFalse($repository->softDeleteByActivityId(
			'activity-1',
			'carol',
			Time::parse('2026-11-11T11:00:00Z'),
		));
		self::assertNull($repository->findByActivityId('activity-1')?->deletedAt);

		self::assertTrue($repository->softDeleteByActivityId(
			'activity-1',
			'bob',
			Time::parse('2026-11-11T11:00:00Z'),
		));
		self::assertSame(
			'2026-11-11T11:00:00Z',
			Time::format($repository->findByActivityId('activity-1')->deletedAt),
		);
		self::assertFalse($repository->softDeleteByActivityId(
			'activity-1',
			'bob',
			Time::parse('2026-11-11T12:00:00Z'),
		));
	}

	public function testSoftDeleteByObjectIsActorScopedAndOnlyDeletesAPost(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote(
			'boost-1',
			'note-1',
			'carol',
			'2026-11-11T10:01:00Z',
			RemotePostKind::Boost,
		));

		self::assertFalse($repository->softDeletePostByObjectId(
			'note-1',
			'carol',
			Time::parse('2026-11-11T11:00:00Z'),
		));
		self::assertNull($repository->findByActivityId('boost-1')?->deletedAt);

		self::assertTrue($repository->softDeletePostByObjectId(
			'note-1',
			'bob',
			Time::parse('2026-11-11T11:00:00Z'),
		));
		self::assertNotNull($repository->findByActivityId('post-1')?->deletedAt);
	}

	public function testTimelineForActorsIsOrderedScopedAndExcludesDeletedRows(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('a-old', 'note-old', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('a-new', 'note-new', 'bob', '2026-11-11T10:02:00Z'));
		$repository->insert($this->remote('carol-post', 'note-carol', 'carol', '2026-11-11T10:03:00Z'));
		$repository->insert($this->remote('gone', 'note-gone', 'bob', '2026-11-11T10:04:00Z'));
		$repository->softDeleteByActivityId('gone', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		$posts = $repository->timelineForActors(['bob', 'bob'], 10);

		self::assertSame(
			['a-new', 'a-old'],
			array_map(static fn (RemotePost $post): string => $post->activityId, $posts),
		);
		self::assertSame([], $repository->timelineForActors([], 10));
		self::assertSame([], $repository->timelineForActors(['nobody'], 10));
	}

	public function testAttachmentLinksAreOrderedReplacedAndLimited(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));

		$repository->linkAttachments('post-1', ['attachment-b', 'attachment-a']);

		self::assertSame(
			['post-1' => ['attachment-b', 'attachment-a']],
			$repository->attachmentIdsFor(['post-1', 'missing']),
		);
		self::assertTrue($repository->isAttachmentLinked('attachment-b'));
		self::assertFalse($repository->isAttachmentLinked('missing'));

		$repository->linkAttachments('post-1', ['attachment-c']);

		self::assertSame(
			['post-1' => ['attachment-c']],
			$repository->attachmentIdsFor(['post-1']),
		);
		self::assertTrue($repository->isAttachmentLinked('attachment-c'));
		self::assertFalse($repository->isAttachmentLinked('attachment-b'));

		$repository->linkAttachments('post-1', []);

		self::assertSame([], $repository->attachmentIdsFor(['post-1']));
		self::assertFalse($repository->isAttachmentLinked('attachment-c'));

		$this->expectException(DatabaseException::class);

		$repository->linkAttachments('post-1', ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11']);
	}

	public function testAttachmentAltTextsRoundTripPerLink(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('post-2', 'note-2', 'carol', '2026-11-11T10:01:00Z'));

		// Alt text belongs to the link row, not the shared attachment: two
		// posts may reference one remote object with different descriptions,
		// and a null stays an explicit "no description" rather than a gap.
		$repository->linkAttachments('post-1', ['shared', 'solo'], [
			'shared' => 'first wording',
			'solo' => null,
		]);
		$repository->linkAttachments('post-2', ['shared'], ['shared' => 'second wording']);

		self::assertSame(
			[
				'post-1' => ['shared' => 'first wording', 'solo' => null],
				'post-2' => ['shared' => 'second wording'],
			],
			$repository->attachmentAltTextsFor(['post-1', 'post-2', 'missing']),
		);

		// A rewrite replaces the whole set, including its descriptions.
		$repository->linkAttachments('post-1', ['shared'], ['shared' => 'edited wording']);

		self::assertSame(
			['post-1' => ['shared' => 'edited wording']],
			$repository->attachmentAltTextsFor(['post-1']),
		);
		self::assertSame(
			['post-2' => ['shared' => 'second wording']],
			$repository->attachmentAltTextsFor(['post-2']),
		);
	}

	public function testMediaUrlsAreReplacedPerActivityAndUnknownOnesStayAbsent(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('post-2', 'note-2', 'bob', '2026-11-11T10:01:00Z'));

		// A revision that never carried an attachments field has no stored
		// set: the import stays additive instead of filtering everything.
		self::assertSame([], $repository->mediaUrlsFor(['post-1', 'missing']));

		$repository->setMediaUrls('post-1', [
			'https://media.example/one.png',
			'https://media.example/two.png',
		]);

		self::assertSame(
			['post-1' => ['https://media.example/one.png', 'https://media.example/two.png']],
			$repository->mediaUrlsFor(['post-1', 'post-2', 'missing']),
		);

		// An emptied field is authoritative: it stores an empty set, which
		// filters every queued candidate out.
		$repository->setMediaUrls('post-1', []);

		self::assertSame(['post-1' => []], $repository->mediaUrlsFor(['post-1']));
	}

	public function testPostsForAttachmentReturnsLinkedPostsIncludingDeletedRows(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('post-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('post-2', 'note-2', 'carol', '2026-11-11T10:01:00Z'));
		$repository->insert($this->remote('other', 'note-3', 'bob', '2026-11-11T10:02:00Z'));

		$repository->linkAttachments('post-1', ['shared', 'only-one']);
		$repository->linkAttachments('post-2', ['shared']);
		$repository->linkAttachments('other', ['only-two']);

		self::assertSame(
			['post-2', 'post-1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->postsForAttachment('shared'),
			),
		);
		self::assertSame(
			['post-1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->postsForAttachment('only-one'),
			),
		);
		self::assertSame([], $repository->postsForAttachment('missing'));

		$repository->softDeleteByActivityId('post-1', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		// Callers apply their own tombstone rule, so deleted rows stay listed.
		self::assertSame(
			['post-2', 'post-1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->postsForAttachment('shared'),
			),
		);
	}

	public function testTimelineForActorsSupportsBeforeAndLimit(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('one', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('two', 'note-2', 'bob', '2026-11-11T10:01:00Z'));
		$repository->insert($this->remote('three', 'note-3', 'bob', '2026-11-11T10:02:00Z'));

		self::assertSame(
			['three', 'two'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->timelineForActors(['bob'], 2),
			),
		);
		self::assertSame(
			['two', 'one'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->timelineForActors(['bob'], 10, Time::parse('2026-11-11T10:02:00Z')),
			),
		);
	}

	public function testTimelineForActorsSupportsAfterCursor(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('one', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('two', 'note-2', 'bob', '2026-11-11T10:01:00Z'));
		$repository->insert($this->remote('three', 'note-3', 'bob', '2026-11-11T10:02:00Z'));
		$repository->insert($this->remote('four', 'note-4', 'carol', '2026-11-11T10:03:00Z'));

		// A bare timestamp pages forward inclusively-exclusive like the
		// before cursor does backwards.
		self::assertSame(
			['three', 'two'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->timelineForActors(['bob'], 10, null, Time::parse('2026-11-11T10:00:30Z')),
			),
		);

		// The (published_at, activity id) pair breaks a same-second tie in
		// both directions without repeating or skipping the cursor row. At
		// 10:02 the activity-id order is three > six > five.
		$repository->insert($this->remote('five', 'note-5', 'bob', '2026-11-11T10:02:00Z'));
		$repository->insert($this->remote('six', 'note-6', 'bob', '2026-11-11T10:02:00Z'));

		self::assertSame(
			['three', 'six', 'five'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->timelineForActors(
					['bob'],
					10,
					null,
					new TimelineCursor(Time::parse('2026-11-11T10:01:00Z'), 'two'),
				),
			),
		);
		self::assertSame(
			['five', 'two', 'one'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->timelineForActors(
					['bob'],
					10,
					new TimelineCursor(Time::parse('2026-11-11T10:02:00Z'), 'six'),
				),
			),
		);
	}

	public function testFindByActivityIdsReturnsRowsIncludingDeleted(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote('activity-2', 'note-2', 'bob', '2026-11-11T10:01:00Z'));
		$repository->softDeleteByActivityId('activity-2', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		$found = $repository->findByActivityIds(['activity-1', 'activity-2', 'missing', 'activity-1']);

		self::assertSame(['activity-1', 'activity-2'], array_keys($found));
		self::assertNull($found['activity-1']->deletedAt);
		self::assertNotNull($found['activity-2']->deletedAt);
		self::assertSame([], $repository->findByActivityIds([]));
	}

	public function testPublicPostsSinceIsWindowedPublicOnlyAndDeterministic(): void
	{
		$repository = $this->repository();
		$public = Visibility::Public;
		$repository->insert($this->remote('a1', 'o1', 'bob', '2026-11-11T10:00:00Z', audience: $public));
		$repository->insert($this->remote('a2', 'o2', 'bob', '2026-11-11T10:00:00Z', audience: $public));
		$repository->insert($this->remote('a3', 'o3', 'bob', '2026-11-11T10:01:00Z', audience: $public));
		$repository->insert($this->remote('a4', 'o4', 'bob', '2026-11-11T10:02:00Z', audience: Visibility::Followers));
		$repository->insert($this->remote('a5', 'o5', 'bob', '2026-11-11T10:03:00Z'));
		$repository->insert($this->remote('a6', 'o6', 'bob', '2026-11-10T09:00:00Z', audience: $public));
		$repository->insert($this->remote('a7', 'o7', 'bob', '2026-11-11T10:04:00Z', kind: RemotePostKind::Boost, audience: $public));
		$repository->insert($this->remote('a8', 'o8', 'bob', '2026-11-11T10:05:00Z', audience: $public));
		$repository->softDeleteByActivityId('a8', 'bob', Time::parse('2026-11-11T11:00:00Z'));

		$since = Time::parse('2026-11-11T00:00:00Z');
		$posts = $repository->publicPostsSince($since, 10);

		// Newest first, activity id descending on a timestamp tie; followers,
		// unknown, boosted, deleted and out-of-window rows never appear.
		self::assertSame(['a3', 'a2', 'a1'], array_map(
			static fn (RemotePost $post): string => $post->activityId,
			$posts,
		));
		self::assertSame(['a3'], array_map(
			static fn (RemotePost $post): string => $post->activityId,
			$repository->publicPostsSince($since, 1),
		));
		self::assertSame([], $repository->publicPostsSince(Time::parse('2026-11-12T00:00:00Z'), 10));
	}

	public function testUpdatePostContentCanChangeTheAudience(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote(
			'activity-1',
			'note-1',
			'bob',
			'2026-11-11T10:00:00Z',
			audience: Visibility::Public,
		));

		$updated = Time::parse('2026-11-11T11:00:00Z');
		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'edited',
			null,
			$updated,
			Visibility::Followers,
		));

		$found = $repository->findPostByObjectId('note-1');
		self::assertNotNull($found);
		self::assertSame(Visibility::Followers, $found->audience);
		self::assertSame('edited', $found->content);

		// A null audience keeps the stored one, so a content-only edit never
		// widens or narrows by accident.
		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'edited again',
			null,
			Time::parse('2026-11-11T12:00:00Z'),
		));

		$found = $repository->findPostByObjectId('note-1');
		self::assertNotNull($found);
		self::assertSame(Visibility::Followers, $found->audience);
	}

	public function testUpdatePostContentAppliesAndClearsTheTypedRevision(): void
	{
		$repository = $this->repository();
		$repository->insert(new RemotePost(
			activityId: 'activity-1',
			objectId: 'note-1',
			actorId: 'bob',
			kind: RemotePostKind::Post,
			content: 'before',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:00:00Z'),
			objectType: RemoteObjectType::Article,
			metadata: new RemoteObjectMetadata(title: 'Old title'),
		));

		$updated = Time::parse('2026-11-11T11:00:00Z');
		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'after',
			null,
			$updated,
			null,
			RemoteObjectType::Video,
			new RemoteObjectMetadata(media: new RemoteMediaMetadata(durationSeconds: 30, sources: ['video/mp4' => 'https://cdn.example/v.mp4'])),
		));

		$found = $repository->findPostByObjectId('note-1');
		self::assertNotNull($found);
		self::assertSame(RemoteObjectType::Video, $found->objectType);
		self::assertSame(30, $found->metadata?->media?->durationSeconds);
		self::assertNull($found->metadata?->title);

		// A null type keeps the stored one; a null metadata clears it, so an
		// edit that drops the typed fields does not leave them behind.
		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'after again',
			null,
			Time::parse('2026-11-11T12:00:00Z'),
		));

		$found = $repository->findPostByObjectId('note-1');
		self::assertNotNull($found);
		self::assertSame(RemoteObjectType::Video, $found->objectType);
		self::assertNull($found->metadata);
	}

	public function testReplyPolicySurvivesStorageAndAnAmbiguousUpdateKeepsIt(): void
	{
		$repository = $this->repository();
		$repository->insert(new RemotePost(
			activityId: 'activity-1',
			objectId: 'note-1',
			actorId: 'bob',
			kind: RemotePostKind::Post,
			content: 'before',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T10:00:00Z'),
			objectAuthorId: 'bob',
			replyPolicy: new RemoteReplyPolicy(automaticApproval: ['https://www.w3.org/ns/activitystreams#Public']),
		));

		$found = $repository->findPostByObjectId('note-1');
		self::assertNotNull($found);
		self::assertNotNull($found->replyPolicy);
		self::assertSame(
			['https://www.w3.org/ns/activitystreams#Public'],
			$found->replyPolicy->automaticApproval,
		);

		// An update that says nothing about the policy keeps the stored one:
		// removal of the clause on the wire is not proof the restriction went.
		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'after',
			null,
			Time::parse('2026-11-11T11:00:00Z'),
		));
		self::assertNotNull($repository->findPostByObjectId('note-1')?->replyPolicy);

		// An explicit empty policy replaces it: present-but-empty grants
		// nothing, which is a different statement than absent.
		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'after again',
			null,
			Time::parse('2026-11-11T12:00:00Z'),
			replyPolicy: new RemoteReplyPolicy(),
		));
		$policy = $repository->findPostByObjectId('note-1')?->replyPolicy;
		self::assertNotNull($policy);
		self::assertSame([], $policy->automaticApproval);
	}

	public function testUpdatePostContentRefreshesLiveBoostSnapshots(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote(
			'announce-1',
			'note-1',
			'carol',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));

		self::assertTrue($repository->updatePostContent(
			'note-1',
			'bob',
			'edited',
			null,
			Time::parse('2026-11-11T11:00:00Z'),
		));

		$boost = $repository->findByActivityId('announce-1');
		self::assertNotNull($boost);
		self::assertSame('edited', $boost->content);
		self::assertSame('2026-11-11T10:05:00Z', Time::format($boost->publishedAt));
	}

	public function testSoftDeleteBoostsByObjectIdRemovesEveryLiveWrapper(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->remote(
			'announce-1',
			'note-1',
			'carol',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-2',
			'note-1',
			'dave',
			'2026-11-11T10:06:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-other',
			'note-2',
			'carol',
			'2026-11-11T10:07:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-deleted',
			'note-1',
			'erin',
			'2026-11-11T10:08:00Z',
			RemotePostKind::Boost,
		));
		$repository->softDeleteByActivityId(
			'announce-deleted',
			'erin',
			Time::parse('2026-11-11T10:09:00Z'),
		);

		$removed = $repository->softDeleteBoostsByObjectId('note-1', Time::parse('2026-11-11T11:00:00Z'));

		self::assertSame(2, $removed);
		foreach (['announce-1', 'announce-2'] as $activityId) {
			$row = $repository->findByActivityId($activityId);
			self::assertNotNull($row);
			self::assertNotNull($row->deletedAt);
		}
		$other = $repository->findByActivityId('announce-other');
		self::assertNotNull($other);
		self::assertNull($other->deletedAt);
	}

	public function testReplyCountsForObjectsCountsOnlyLivePosts(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote('activity-1', 'note-1', 'bob', '2026-11-11T10:00:00Z'));
		$repository->insert($this->reply('reply-1', 'note-2', 'carol', 'note-1'));
		$repository->insert($this->reply('reply-2', 'note-3', 'dave', 'note-1'));
		$repository->insert($this->reply('reply-3', 'note-4', 'erin', 'note-9'));
		$repository->insert($this->remote(
			'announce-1',
			'note-5',
			'frank',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->reply('reply-deleted', 'note-6', 'gina', 'note-1'));
		$repository->softDeleteByActivityId(
			'reply-deleted',
			'gina',
			Time::parse('2026-11-11T11:00:00Z'),
		);

		$counts = $repository->replyCountsForObjects(['note-1', 'note-9', 'missing']);

		self::assertSame(['note-1' => 2, 'note-9' => 1, 'missing' => 0], $counts);
		self::assertSame([], $repository->replyCountsForObjects([]));
	}

	public function testBoostsForObjectReturnsOnlyLiveBoostsOfTheObject(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote(
			'announce-2',
			'note-1',
			'carol',
			'2026-11-11T10:02:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-1',
			'note-1',
			'bob',
			'2026-11-11T10:01:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote('post-1', 'note-2', 'dave', '2026-11-11T10:03:00Z'));
		$repository->insert($this->remote(
			'announce-other',
			'note-9',
			'erin',
			'2026-11-11T10:04:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-deleted',
			'note-1',
			'frank',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));
		$repository->softDeleteByActivityId(
			'announce-deleted',
			'frank',
			Time::parse('2026-11-11T11:00:00Z'),
		);

		$boosts = $repository->boostsForObject('note-1');

		self::assertSame(['announce-1', 'announce-2'], array_column($boosts, 'activityId'));
		self::assertSame([], $repository->boostsForObject('missing'));
	}

	public function testBoostCountsForObjectsCountsOnlyLiveBoosts(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote(
			'announce-1',
			'note-1',
			'bob',
			'2026-11-11T10:01:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-2',
			'note-1',
			'carol',
			'2026-11-11T10:02:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-3',
			'note-2',
			'dave',
			'2026-11-11T10:03:00Z',
			RemotePostKind::Boost,
		));
		// A boost is account-level: a retransmission by the same actor under
		// a fresh activity id must not inflate the count.
		$repository->insert($this->remote(
			'announce-1-retry',
			'note-1',
			'bob',
			'2026-11-11T10:06:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote('post-1', 'note-3', 'erin', '2026-11-11T10:04:00Z'));
		$repository->insert($this->remote(
			'announce-deleted',
			'note-1',
			'frank',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));
		$repository->softDeleteByActivityId(
			'announce-deleted',
			'frank',
			Time::parse('2026-11-11T11:00:00Z'),
		);

		$counts = $repository->boostCountsForObjects(['note-1', 'note-2', 'missing']);

		self::assertSame(['note-1' => 2, 'note-2' => 1, 'missing' => 0], $counts);
		self::assertSame([], $repository->boostCountsForObjects([]));
	}

	public function testBoostsForObjectPageDeduplicatesActorsAndPagesWithACursor(): void
	{
		$repository = $this->repository();
		$repository->insert($this->remote(
			'announce-1',
			'note-1',
			'bob',
			'2026-11-11T10:01:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-2',
			'note-1',
			'carol',
			'2026-11-11T10:02:00Z',
			RemotePostKind::Boost,
		));
		// A retransmission by the same actor under a fresh activity id is the
		// same member; only its newest row survives.
		$repository->insert($this->remote(
			'announce-1-retry',
			'note-1',
			'bob',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote(
			'announce-3',
			'note-1',
			'dave',
			'2026-11-11T10:03:00Z',
			RemotePostKind::Boost,
		));
		$repository->insert($this->remote('post-9', 'note-9', 'erin', '2026-11-11T10:04:00Z'));

		$page = $repository->boostsForObjectPage('note-1', 2);
		self::assertSame(['announce-1-retry', 'announce-3'], array_column($page, 'activityId'));

		$next = $repository->boostsForObjectPage(
			'note-1',
			2,
			new TimelineCursor(Time::parse('2026-11-11T10:03:00Z'), 'dave'),
		);
		self::assertSame(['announce-2'], array_column($next, 'activityId'));
		self::assertSame([], $repository->boostsForObjectPage('missing', 2));
	}

	public function testQuotesForObjectListsLiveQuotesNewestFirstWithACursor(): void
	{
		$repository = $this->repository();
		$repository->insert($this->quote('quote-1', 'quote-post-1', 'alice', '2026-11-11T10:01:00Z'));
		$repository->insert($this->quote('quote-2', 'quote-post-2', 'bob', '2026-11-11T10:02:00Z'));
		// A second live row of the same quoted post loses to the newest.
		$repository->insert($this->quote('quote-2-retry', 'quote-post-2', 'bob', '2026-11-11T10:04:00Z'));
		$repository->insert($this->quote('quote-3', 'quote-post-3', 'carol', '2026-11-11T10:03:00Z'));
		// A quote of a different object is not a member of this collection.
		$repository->insert($this->quote('quote-other', 'quote-post-4', 'erin', '2026-11-11T10:06:00Z', 'note-9'));
		$repository->insert($this->remote(
			'boost-of-quote',
			'quote-post-1',
			'dave',
			'2026-11-11T10:05:00Z',
			RemotePostKind::Boost,
		));

		$page = $repository->quotesForObject('note-1', 2);
		self::assertSame(['quote-2-retry', 'quote-3'], array_column($page, 'activityId'));

		$next = $repository->quotesForObject(
			'note-1',
			2,
			new TimelineCursor(Time::parse('2026-11-11T10:03:00Z'), 'quote-post-3'),
		);
		self::assertSame(['quote-1'], array_column($next, 'activityId'));
		self::assertSame([], $repository->quotesForObject('missing', 2));
	}

	private function quote(
		string $activityId,
		string $objectId,
		string $actorId,
		string $publishedAt,
		string $quotedObjectId = 'note-1',
	): RemotePost {
		return new RemotePost(
			$activityId,
			$objectId,
			$actorId,
			RemotePostKind::Post,
			'a quote',
			null,
			Time::parse($publishedAt),
			$actorId,
			quotedObjectId: $quotedObjectId,
		);
	}

	public function testPublicTimelineIsPublicOnlyOrderedDedupedAndPaged(): void
	{
		$repository = $this->repository();
		$public = Visibility::Public;
		$repository->insert($this->remote('a1', 'o1', 'bob', '2026-11-11T10:00:00Z', audience: $public));
		$repository->insert($this->remote('a2', 'o2', 'bob', '2026-11-11T10:01:00Z', audience: $public));
		// A second delivery of the same object under a fresh activity id is
		// the same post: only the newest row may appear.
		$repository->insert($this->remote('a2-retry', 'o2', 'bob', '2026-11-11T10:03:00Z', audience: $public));
		$repository->insert($this->remote('a3', 'o3', 'bob', '2026-11-11T10:02:00Z', audience: $public));
		$repository->insert($this->remote('followers', 'o4', 'bob', '2026-11-11T10:04:00Z', audience: Visibility::Followers));
		$repository->insert($this->remote('unknown', 'o5', 'bob', '2026-11-11T10:05:00Z'));
		$repository->insert($this->remote('boost', 'o6', 'bob', '2026-11-11T10:06:00Z', RemotePostKind::Boost, $public));
		$repository->insert($this->remote('deleted', 'o7', 'bob', '2026-11-11T10:07:00Z', audience: $public));
		$repository->softDeleteByActivityId('deleted', 'bob', Time::parse('2026-11-11T11:00:00Z'));
		$repository->insert(new RemotePost(
			'reply-1',
			'o8',
			'carol',
			RemotePostKind::Post,
			'a reply',
			null,
			Time::parse('2026-11-11T10:08:00Z'),
			'carol',
			inReplyToId: 'o1',
			audience: $public,
		));

		$posts = $repository->publicTimeline(10);

		self::assertSame(
			['reply-1', 'a2-retry', 'a3', 'a1'],
			array_map(static fn (RemotePost $post): string => $post->activityId, $posts),
		);
		self::assertSame(
			['a2-retry', 'a3', 'a1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->publicTimeline(10, hideReplies: true),
			),
		);
		self::assertSame(
			['a3', 'a1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->publicTimeline(10, new TimelineCursor(Time::parse('2026-11-11T10:03:00Z'), 'a2-retry')),
			),
		);
	}

	public function testHashtagTimelineMatchesOnlyTheRequestedTag(): void
	{
		$repository = $this->repository();
		$public = Visibility::Public;
		$repository->insert($this->tagged('t1', 'o1', 'bob', '2026-11-11T10:00:00Z', ['news', 'tech'], $public));
		$repository->insert($this->tagged('t2', 'o2', 'carol', '2026-11-11T10:01:00Z', ['news'], $public));
		$repository->insert($this->tagged('t3', 'o3', 'dave', '2026-11-11T10:02:00Z', ['tech'], $public));
		$repository->insert($this->tagged('t4', 'o4', 'erin', '2026-11-11T10:03:00Z', ['news'], Visibility::Followers));
		$repository->insert($this->tagged('t5', 'o5', 'frank', '2026-11-11T10:04:00Z', ['news']));
		$repository->insert($this->tagged('t6', 'o6', 'gina', '2026-11-11T10:05:00Z', ['news'], $public, RemotePostKind::Boost));

		$posts = $repository->hashtagTimeline('news', 10);

		self::assertSame(
			['t2', 't1'],
			array_map(static fn (RemotePost $post): string => $post->activityId, $posts),
		);
		self::assertSame(
			['t3', 't1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->hashtagTimeline('tech', 10),
			),
		);
					self::assertSame(
			['t2'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->hashtagTimeline('news', 10, after: new TimelineCursor(Time::parse('2026-11-11T10:00:00Z'), 't1')),
			),
		);
		self::assertSame([], $repository->hashtagTimeline('missing', 10));
	}

	public function testFollowedHashtagTimelineMatchesAnyFollowedTag(): void
	{
		$repository = $this->repository();
		$public = Visibility::Public;
		$repository->insert($this->tagged('f1', 'o1', 'bob', '2026-11-11T10:00:00Z', ['news'], $public));
		$repository->insert($this->tagged('f2', 'o2', 'carol', '2026-11-11T10:01:00Z', ['tech', 'news'], $public));
		$repository->insert($this->tagged('f3', 'o3', 'dave', '2026-11-11T10:02:00Z', ['sports'], $public));

		$posts = $repository->followedHashtagTimeline(['news', 'sports'], 10);

		// A post carrying two followed tags appears once.
		self::assertSame(
			['f3', 'f2', 'f1'],
			array_map(static fn (RemotePost $post): string => $post->activityId, $posts),
		);
		self::assertSame([], $repository->followedHashtagTimeline([], 10));
	}

	public function testUpdatePostContentReplacesHashtagsOnlyWhenGiven(): void
	{
		$repository = $this->repository();
		$repository->insert($this->tagged('u1', 'o1', 'bob', '2026-11-11T10:00:00Z', ['old'], Visibility::Public));

		// A null set keeps the stored tags, like the audience does.
		self::assertTrue($repository->updatePostContent(
			'o1',
			'bob',
			'edited',
			null,
			Time::parse('2026-11-11T11:00:00Z'),
		));
		self::assertSame(['old'], $repository->findPostByObjectId('o1')?->hashtags);
		self::assertSame(
			['u1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->hashtagTimeline('old', 10),
			),
		);

		self::assertTrue($repository->updatePostContent(
			'o1',
			'bob',
			'edited #new',
			null,
			Time::parse('2026-11-11T12:00:00Z'),
			hashtags: ['new'],
		));

		self::assertSame(['new'], $repository->findPostByObjectId('o1')?->hashtags);
		self::assertSame([], $repository->hashtagTimeline('old', 10));
		self::assertSame(
			['u1'],
			array_map(
				static fn (RemotePost $post): string => $post->activityId,
				$repository->hashtagTimeline('new', 10),
			),
		);
	}

	private function tagged(
		string $activityId,
		string $objectId,
		string $actorId,
		string $publishedAt,
		array $hashtags,
		?Visibility $audience = null,
		RemotePostKind $kind = RemotePostKind::Post,
	): RemotePost {
		return new RemotePost(
			$activityId,
			$objectId,
			$actorId,
			$kind,
			'content of ' . $activityId,
			null,
			Time::parse($publishedAt),
			$actorId,
			audience: $audience,
			hashtags: $hashtags,
		);
	}

	private function reply(string $activityId, string $objectId, string $actorId, string $inReplyToId): RemotePost
	{
		return new RemotePost(
			$activityId,
			$objectId,
			$actorId,
			RemotePostKind::Post,
			'a reply',
			null,
			Time::parse('2026-11-11T10:01:00Z'),
			$actorId,
			inReplyToId: $inReplyToId,
		);
	}

	protected function remote(
		string $activityId,
		string $objectId,
		string $actorId,
		string $publishedAt,
		RemotePostKind $kind = RemotePostKind::Post,
		?Visibility $audience = null,
	): RemotePost {
		return new RemotePost(
			$activityId,
			$objectId,
			$actorId,
			$kind,
			'content of ' . $activityId,
			null,
			Time::parse($publishedAt),
			$actorId,
			audience: $audience,
		);
	}
}
