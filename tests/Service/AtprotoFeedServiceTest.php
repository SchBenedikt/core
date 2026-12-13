<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountCollectionResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedGenerator;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoLabelerRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Protocol\Atproto\AtprotoFeedException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoFeedReader;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineItem;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelinePage;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineReader;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoFeedService;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class AtprotoFeedServiceTest extends TestCase
{
	private const FEED_URI = 'at://did:plc:alice.test/app.bsky.feed.generator/hot';

	private const OTHER_FEED_URI = 'at://did:plc:bob.test/app.bsky.feed.generator/cool';

	private InMemoryAtprotoFeedSubscriptionRepository $subscriptions;

	private FakeFeedReader $reader;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->subscriptions = new InMemoryAtprotoFeedSubscriptionRepository();
		$this->reader = new FakeFeedReader();
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testSubscribeResolvesTheGeneratorAndStoresASnapshot(): void
	{
		$service = $this->service();

		$subscription = $service->subscribe('alice', self::FEED_URI, pinned: true);

		self::assertSame('did:plc:alice', $subscription->accountDid);
		self::assertSame('bafy-generator-1', $subscription->cid);
		self::assertSame('What\'s Hot', $subscription->name);
		self::assertSame('alice.test', $subscription->creatorHandle);
		self::assertTrue($subscription->pinned);
		self::assertSame([self::FEED_URI], array_map(
			static fn ($s): string => $s->feedUri,
			$service->subscriptions('alice'),
		));
	}

	public function testResubscribingRefreshesTheSnapshotButKeepsTheSaveTime(): void
	{
		$service = $this->service();
		$service->subscribe('alice', self::FEED_URI);

		$this->clock = new FrozenClock(Time::parse('2026-11-11T12:00:00Z'));
		$service = $this->service();
		$updated = $service->subscribe('alice', self::FEED_URI, pinned: true);

		self::assertSame('bafy-generator-2', $updated->cid);
		self::assertTrue($updated->pinned);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($updated->createdAt));
	}

	public function testSubscribeRejectsANonGeneratorUri(): void
	{
		$this->expectException(ValidationException::class);

		$this->service()->subscribe('alice', 'at://did:plc:alice/app.bsky.feed.post/abc');
	}

	public function testAnUnknownGeneratorIsNotStored(): void
	{
		$this->reader->generatorErrorReason = AtprotoFeedException::GENERATOR_UNAVAILABLE;

		try {
			$this->service()->subscribe('alice', self::OTHER_FEED_URI);
			self::fail('Expected an AtprotoFeedException.');
		} catch (AtprotoFeedException $exception) {
			self::assertSame(AtprotoFeedException::GENERATOR_UNAVAILABLE, $exception->reason);
		}

		self::assertSame([], $this->subscriptions->subscriptions('alice'));
	}

	public function testUnsubscribeIsIdempotentAndIdentityScoped(): void
	{
		$service = $this->service();
		$service->subscribe('alice', self::FEED_URI);

		// Removing an unknown feed is a no-op.
		$service->unsubscribe('alice', self::OTHER_FEED_URI);
		self::assertCount(1, $service->subscriptions('alice'));

		$service->unsubscribe('alice', self::FEED_URI);
		self::assertSame([], $service->subscriptions('alice'));
	}

	public function testAccountSwitchKeepsSubscriptionsSeparate(): void
	{
		$service = $this->service(accounts: $this->twoIdentities());

		$service->subscribe('alice', self::FEED_URI);
		$service->subscribe('alice', self::OTHER_FEED_URI, accountDid: 'did:plc:alice2');

		$all = $service->subscriptions('alice');
		self::assertCount(2, $all);

		$second = $service->subscriptions('alice', 'did:plc:alice2');
		self::assertCount(1, $second);
		self::assertSame(self::OTHER_FEED_URI, $second[0]->feedUri);
		self::assertSame('did:plc:alice2', $second[0]->accountDid);

		// Unsubscribing without an identity clears the feed under every identity.
		$service->unsubscribe('alice', self::FEED_URI);
		self::assertCount(1, $service->subscriptions('alice'));
	}

	public function testFeedPassesTheCursorAndFiltersLabelsAndAuthors(): void
	{
		$moderation = new class implements AtprotoModerationPolicy {
			public function allowsAuthor(string $did): bool
			{
				return $did !== 'did:plc:blocked';
			}

			public function allowsLabel(AtprotoLabel $label): bool
			{
				return $label->value !== 'spam';
			}
		};
		$service = $this->service(moderation: $moderation);
		$this->reader->page = new AtprotoTimelinePage([
			new AtprotoTimelineItem(
				uri: 'at://did:plc:bob/app.bsky.feed.post/1',
				cid: 'c1',
				authorDid: 'did:plc:bob',
				authorHandle: 'bob.test',
				authorDisplayName: null,
				text: 'clean',
				createdAt: '2026-11-11T09:00:00Z',
				replyCount: 0,
				repostCount: 0,
				likeCount: 1,
				embed: null,
			),
			new AtprotoTimelineItem(
				uri: 'at://did:plc:carol/app.bsky.feed.post/2',
				cid: 'c2',
				authorDid: 'did:plc:carol',
				authorHandle: 'carol.test',
				authorDisplayName: null,
				text: 'labelled',
				createdAt: '2026-11-11T09:01:00Z',
				replyCount: 0,
				repostCount: 0,
				likeCount: 0,
				embed: null,
				labels: [new AtprotoLabel('spam', 'did:plc:labeler')],
			),
			new AtprotoTimelineItem(
				uri: 'at://did:plc:blocked/app.bsky.feed.post/3',
				cid: 'c3',
				authorDid: 'did:plc:blocked',
				authorHandle: 'blocked.test',
				authorDisplayName: null,
				text: 'blocked author',
				createdAt: '2026-11-11T09:02:00Z',
				replyCount: 0,
				repostCount: 0,
				likeCount: 0,
				embed: null,
			),
		], 'page-2');

		$page = $service->feed('alice', self::FEED_URI, limit: 10, cursor: 'page-1');

		self::assertSame('page-2', $page->cursor);
		self::assertCount(1, $page->items);
		self::assertSame('at://did:plc:bob/app.bsky.feed.post/1', $page->items[0]->uri);
		self::assertSame(self::FEED_URI, $this->reader->lastFeedUri);
		self::assertSame('page-1', $this->reader->lastCursor);
	}

	public function testSuggestedFeedsAreFilteredByAuthorPolicy(): void
	{
		$moderation = new class implements AtprotoModerationPolicy {
			public function allowsAuthor(string $did): bool
			{
				return $did === 'did:plc:alice.test';
			}

			public function allowsLabel(AtprotoLabel $label): bool
			{
				return true;
			}
		};
		$service = $this->service(moderation: $moderation);
		$this->reader->suggested = [
			$this->generator(self::FEED_URI, 'did:plc:alice.test'),
			$this->generator(self::OTHER_FEED_URI, 'did:plc:bob.test'),
		];

		$suggested = $service->suggested('alice');

		self::assertCount(1, $suggested);
		self::assertSame(self::FEED_URI, $suggested[0]->uri);
	}

	public function testAnUnlinkedUserCannotUseFeeds(): void
	{
		$this->expectException(AtprotoAccountNotConnectedException::class);

		$this->service()->subscriptions('mallory');
	}

	public function testWithoutAnAppViewReaderFeedsAreNotConfigured(): void
	{
		$service = new AtprotoFeedService(
			new InMemoryAtprotoAccountResolver([
				'alice' => new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token'),
			]),
			null,
			$this->subscriptions,
			null,
			$this->clock,
		);

		$this->expectException(AtprotoNotConfiguredException::class);

		$service->subscriptions('alice');
	}

	public function testTheViewerLabelPolicyHidesAndMarksSubscribedLabelerLabels(): void
	{
		$labelers = new InMemoryAtprotoLabelerRepository();
		$accounts = new InMemoryAtprotoAccountResolver([
			'alice' => new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token'),
		]);
		$labelerService = new AtprotoLabelerService($accounts, $labelers, $this->clock);
		$labelerService->subscribe('alice', 'did:plc:labeler');
		$labelerService->setPreference('alice', 'spam', 'hide');

		$service = $this->service(labelers: $labelerService);
		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'did:plc:bob', 'hidden', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/2', 'did:plc:bob', 'warned', [
				new AtprotoLabel('gore', 'did:plc:labeler'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/3', 'did:plc:bob', 'unsubscribed', [
				new AtprotoLabel('spam', 'did:plc:stranger'),
			]),
		], null);

		$page = $service->feed('alice', self::FEED_URI);

		self::assertCount(2, $page->items);
		self::assertSame('warned', $page->items[0]->text);
		self::assertNotNull($page->items[0]->labelVerdict);
		self::assertSame('warn', $page->items[0]->labelVerdict->action->value);
		self::assertSame('unsubscribed', $page->items[1]->text);
		self::assertNull($page->items[1]->labelVerdict);
	}

	public function testALabelledItemFailsClosedWithoutViewerContext(): void
	{
		// No labeler service wired: a labelled item must not be served
		// unjudged, matching the timeline and search read paths.
		$service = $this->service();
		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'did:plc:bob', 'clean'),
			$this->item('at://did:plc:bob/app.bsky.feed.post/2', 'did:plc:bob', 'labelled', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
		], null);

		$page = $service->feed('alice', self::FEED_URI);

		self::assertCount(1, $page->items);
		self::assertSame('clean', $page->items[0]->text);
	}

	private function item(string $uri, string $authorDid, string $text, array $labels = []): AtprotoTimelineItem
	{
		return new AtprotoTimelineItem(
			uri: $uri,
			cid: 'cid-' . $uri,
			authorDid: $authorDid,
			authorHandle: 'bob.test',
			authorDisplayName: null,
			text: $text,
			createdAt: '2026-11-11T09:00:00Z',
			replyCount: 0,
			repostCount: 0,
			likeCount: 0,
			embed: null,
			labels: $labels,
		);
	}

	private function service(
		?AtprotoFeedSubscriptionRepository $subscriptions = null,
		?AtprotoAccountResolver $accounts = null,
		?AtprotoModerationPolicy $moderation = null,
		?AtprotoLabelerService $labelers = null,
	): AtprotoFeedService {
		$accounts ??= new InMemoryAtprotoAccountResolver([
			'alice' => new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token'),
		]);

		return new AtprotoFeedService(
			$accounts,
			$this->reader,
			$subscriptions ?? $this->subscriptions,
			$moderation,
			$this->clock,
			$labelers,
		);
	}

	private function twoIdentities(): AtprotoAccountCollectionResolver
	{
		$first = new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token');
		$second = new AtprotoAccount('did:plc:alice2', 'alice-two.test', 'https://pds2.example', 'token2');

		return new class($first, $second) implements AtprotoAccountCollectionResolver {
			public function __construct(private readonly AtprotoAccount $first, private readonly AtprotoAccount $second) {}

			public function resolve(string $localUserId): ?AtprotoAccount
			{
				return $this->first;
			}

			public function resolveAll(string $localUserId): array
			{
				return [$this->first, $this->second];
			}
		};
	}

	private function generator(string $uri, string $did): AtprotoFeedGenerator
	{
		return new AtprotoFeedGenerator(
			uri: $uri,
			cid: 'bafy-' . $did,
			did: $did,
			creatorHandle: 'creator.test',
			displayName: 'Feed',
			description: null,
			avatar: null,
			createdAt: null,
			likeCount: 0,
		);
	}
}

/**
 * Scripted AppView feed reader: canned answers, recorded calls.
 */
final class FakeFeedReader implements AtprotoFeedReader
{
	public ?string $generatorErrorReason = null;

	public ?AtprotoTimelinePage $page = null;

	/** @var list<AtprotoFeedGenerator> */
	public array $suggested = [];

	public ?string $lastFeedUri = null;

	public ?string $lastCursor = null;

	private int $generatorCalls = 0;

	public function getFeedGenerator(AtprotoAccount $account, string $feedUri): AtprotoFeedGenerator
	{
		if ($this->generatorErrorReason !== null) {
			throw new AtprotoFeedException($this->generatorErrorReason, 'nope');
		}

		$this->generatorCalls++;

		return new AtprotoFeedGenerator(
			uri: $feedUri,
			cid: 'bafy-generator-' . $this->generatorCalls,
			did: 'did:plc:alice.test',
			creatorHandle: 'alice.test',
			displayName: 'What\'s Hot',
			description: null,
			avatar: null,
			createdAt: null,
			likeCount: 0,
		);
	}

	public function getFeed(
		AtprotoAccount $account,
		string $feedUri,
		int $limit = AtprotoTimelineReader::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoTimelinePage {
		$this->lastFeedUri = $feedUri;
		$this->lastCursor = $cursor;

		return $this->page ?? new AtprotoTimelinePage([], null);
	}

	public function getSuggestedFeeds(AtprotoAccount $account, int $limit = AtprotoFeedReader::SUGGESTED_LIMIT): array
	{
		return $this->suggested;
	}
}
