<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\InMemoryFeedMarkerRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\FeedAnchorProbe;
use AlohaSocial\Core\Service\FeedMarkerLimitException;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * Per-account feed read anchors: monotonic advance, explicit reset, the
 * per-account feed cap and recovery when the anchored post is deleted.
 */
final class FeedMarkerServiceTest extends TestCase
{
	private InMemoryFeedMarkerRepository $markers;

	private InMemoryPostRepository $posts;

	private InMemoryRemotePostRepository $remotePosts;

	private FeedMarkerService $service;

	protected function setUp(): void
	{
		$this->markers = new InMemoryFeedMarkerRepository();
		$this->posts = new InMemoryPostRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->service = new FeedMarkerService(
			$this->markers,
			new FrozenClock(Time::parse('2026-11-25T12:00:00Z')),
			new FeedAnchorProbe($this->posts, $this->remotePosts),
		);
	}

	public function testAdvanceIsMonotonicAndResetClears(): void
	{
		$this->service->advance('alice', 'home', 'post-9', Time::parse('2026-11-25T10:30:00Z'));

		// A stale writer cannot rewind the stored position; the service
		// reports the winning anchor, not the rejected one.
		$stored = $this->service->advance('alice', 'home', 'post-0', Time::parse('2026-11-25T09:00:00Z'));
		self::assertSame('post-9', $stored->anchorPostId);
		self::assertSame('post-9', $this->service->marker('alice', 'home')?->anchorPostId);

		// The same second with a later id still advances, matching timeline
		// tie-break order, and repeating the same anchor is a no-op.
		$sameSecond = $this->service->advance('alice', 'home', 'post-zz', Time::parse('2026-11-25T10:30:00Z'));
		self::assertSame('post-zz', $sameSecond->anchorPostId);
		$repeat = $this->service->advance('alice', 'home', 'post-zz', Time::parse('2026-11-25T10:30:00Z'));
		self::assertSame('post-zz', $repeat->anchorPostId);

		$this->service->reset('alice', 'home');
		self::assertNull($this->service->marker('alice', 'home'));

		// After a reset the feed is new again and accepts any anchor.
		$restarted = $this->service->advance('alice', 'home', 'post-1', Time::parse('2026-11-25T08:00:00Z'));
		self::assertSame('post-1', $restarted->anchorPostId);
	}

	public function testMarkersAreScopedToTheirOwner(): void
	{
		$this->service->advance('alice', 'home', 'post-9', Time::parse('2026-11-25T10:30:00Z'));

		self::assertNull($this->service->marker('bob', 'home'));
		self::assertNull($this->service->marker('alice', 'public'));
	}

	public function testAFeedNameCapBoundsStoredMarkersPerAccount(): void
	{
		for ($index = 0; $index < FeedMarkerService::MAX_FEEDS_PER_USER; ++$index) {
			$this->service->advance(
				'alice',
				'feed-' . $index,
				'post-' . $index,
				Time::parse('2026-11-25T10:00:00Z'),
			);
		}

		$this->expectException(FeedMarkerLimitException::class);
		$this->service->advance('alice', 'feed-overflow', 'post-x', Time::parse('2026-11-25T10:00:00Z'));
	}

	public function testTheFeedCapDoesNotBlockExistingFeedsOrOtherAccounts(): void
	{
		for ($index = 0; $index < FeedMarkerService::MAX_FEEDS_PER_USER; ++$index) {
			$this->service->advance(
				'alice',
				'feed-' . $index,
				'post-' . $index,
				Time::parse('2026-11-25T10:00:00Z'),
			);
		}

		// An existing feed still advances at the cap.
		$advanced = $this->service->advance('alice', 'feed-0', 'post-new', Time::parse('2026-11-25T11:00:00Z'));
		self::assertSame('post-new', $advanced->anchorPostId);

		// The cap is per account: bob is unaffected.
		$bob = $this->service->advance('bob', 'feed-overflow', 'post-b', Time::parse('2026-11-25T10:00:00Z'));
		self::assertSame('post-b', $bob->anchorPostId);

		// Resetting frees a slot for a new feed name.
		$this->service->reset('alice', 'feed-0');
		$freed = $this->service->advance('alice', 'feed-overflow', 'post-x', Time::parse('2026-11-25T10:00:00Z'));
		self::assertSame('post-x', $freed->anchorPostId);
	}

	public function testAFetchedPostIsNeverMarkedReadByTheMarkerService(): void
	{
		// Reading a marker that was never written stays empty; nothing in
		// the service advances anchors as a side effect of reads.
		$this->service->marker('alice', 'home');
		$this->service->marker('alice', 'home');

		self::assertNull($this->service->marker('alice', 'home'));
	}

	public function testADeletedLocalAnchorResetsTheMarker(): void
	{
		$this->posts->insert(new Post(
			'post-1',
			'alice',
			'gone soon',
			Visibility::Public,
			Time::parse('2026-11-25T09:00:00Z'),
		));
		$this->service->advance('alice', 'home', 'post-1', Time::parse('2026-11-25T09:00:00Z'));
		self::assertNotNull($this->service->marker('alice', 'home'));

		$this->posts->softDelete('post-1', Time::parse('2026-11-25T11:00:00Z'));

		// The dead anchor recovers with reset semantics: nothing is read.
		self::assertNull($this->service->marker('alice', 'home'));
	}

	public function testADeletedAnchorDoesNotBlockReanchoringWithAnOlderPosition(): void
	{
		$this->posts->insert(new Post(
			'post-1',
			'alice',
			'gone soon',
			Visibility::Public,
			Time::parse('2026-11-25T09:00:00Z'),
		));
		$this->service->advance('alice', 'home', 'post-1', Time::parse('2026-11-25T10:30:00Z'));
		$this->posts->softDelete('post-1', Time::parse('2026-11-25T11:00:00Z'));

		// Without recovery the dead anchor's newer timestamp would reject
		// this older position forever; the cleared marker accepts it.
		$reanchored = $this->service->advance('alice', 'home', 'post-0', Time::parse('2026-11-25T08:00:00Z'));
		self::assertSame('post-0', $reanchored->anchorPostId);
		self::assertSame('post-0', $this->service->marker('alice', 'home')?->anchorPostId);
	}

	public function testADeletedRemoteAnchorResetsTheMarker(): void
	{
		$this->remotePosts->insert(new RemotePost(
			activityId: 'https://peer.example/activities/1',
			objectId: 'https://peer.example/objects/1',
			actorId: 'https://peer.example/@carol',
			kind: RemotePostKind::Post,
			content: 'remote',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-25T09:00:00Z'),
		));
		$this->service->advance(
			'alice',
			'home',
			'https://peer.example/activities/1',
			Time::parse('2026-11-25T09:00:00Z'),
		);
		self::assertNotNull($this->service->marker('alice', 'home'));

		$this->remotePosts->softDeletePostByObjectId(
			'https://peer.example/objects/1',
			'https://peer.example/@carol',
			Time::parse('2026-11-25T11:00:00Z'),
		);

		self::assertNull($this->service->marker('alice', 'home'));
	}

	public function testAnAnchorTheCoreDoesNotStoreIsKept(): void
	{
		// Feeds may anchor on objects the core never imported — notification
		// ids, filtered-out posts — so an unknown anchor is not "deleted".
		$this->service->advance('alice', 'notifications', 'notification-42', Time::parse('2026-11-25T09:00:00Z'));

		$marker = $this->service->marker('alice', 'notifications');
		self::assertNotNull($marker);
		self::assertSame('notification-42', $marker->anchorPostId);
	}

	public function testBoundaryReturnsNullForAnUnusableFeedName(): void
	{
		self::assertNull($this->service->boundary('alice', 'not a feed!'));
		self::assertNull($this->service->boundary('alice', 'home'));

		$this->service->advance('alice', 'home', 'post-1', Time::parse('2026-11-25T09:00:00Z'));
		$boundary = $this->service->boundary('alice', 'home');
		self::assertNotNull($boundary);
		self::assertSame('post-1', $boundary->anchorPostId);
	}
}
