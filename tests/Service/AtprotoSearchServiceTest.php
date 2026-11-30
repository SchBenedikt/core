<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoLabelerRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Protocol\Atproto\AtprotoActorSearchPage;
use AlohaSocial\Core\Protocol\Atproto\AtprotoActorSearchResult;
use AlohaSocial\Core\Protocol\Atproto\AtprotoSearchReader;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineItem;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelinePage;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\Atproto\AtprotoSearchService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_map;

final class AtprotoSearchServiceTest extends TestCase
{
	private FakeSearchReader $reader;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->reader = new FakeSearchReader();
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testPostSearchReadsAsTheResolvedIdentityAndKeepsTheCursor(): void
	{
		$this->reader->postPage = new AtprotoTimelinePage([
			$this->post('at://did:plc:bob/app.bsky.feed.post/1', 'clean'),
		], 'page-2');

		$page = $this->service()->posts('alice', 'hello', limit: 10, cursor: 'page-1', sort: AtprotoSearchReader::SORT_LATEST);

		self::assertSame('page-2', $page->cursor);
		self::assertCount(1, $page->items);
		self::assertSame('clean', $page->items[0]->text);
		self::assertSame('did:plc:alice', $this->reader->lastAccount?->did);
		self::assertSame('hello', $this->reader->lastQuery);
		self::assertSame(10, $this->reader->lastLimit);
		self::assertSame('page-1', $this->reader->lastCursor);
		self::assertSame(AtprotoSearchReader::SORT_LATEST, $this->reader->lastSort);
	}

	public function testActorSearchReadsAsTheResolvedIdentityAndKeepsTheCursor(): void
	{
		$this->reader->actorPage = new AtprotoActorSearchPage([
			$this->actor('did:plc:bob'),
		], 'actors-2');

		$page = $this->service()->actors('alice', 'bob', limit: 5, cursor: 'actors-1');

		self::assertSame('actors-2', $page->cursor);
		self::assertCount(1, $page->actors);
		self::assertSame('did:plc:bob', $page->actors[0]->did);
		self::assertSame('bob.test', $page->actors[0]->handle);
		self::assertSame('did:plc:alice', $this->reader->lastAccount?->did);
		self::assertSame('bob', $this->reader->lastActorQuery);
		self::assertSame(5, $this->reader->lastActorLimit);
		self::assertSame('actors-1', $this->reader->lastActorCursor);
	}

	public function testAnUnlinkedUserCannotSearch(): void
	{
		$this->expectException(AtprotoAccountNotConnectedException::class);

		$this->service()->posts('mallory', 'hello');
	}

	public function testWithoutAnAppViewReaderSearchIsNotConfigured(): void
	{
		$service = new AtprotoSearchService($this->accounts(), null, null);

		$this->expectException(AtprotoNotConfiguredException::class);

		$service->posts('alice', 'hello');
	}

	public function testLabelledItemsFailClosedWithoutALabelerService(): void
	{
		$this->reader->postPage = new AtprotoTimelinePage([
			$this->post('at://did:plc:bob/app.bsky.feed.post/1', 'labelled', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
			$this->post('at://did:plc:bob/app.bsky.feed.post/2', 'plain'),
		], null);
		$this->reader->actorPage = new AtprotoActorSearchPage([
			$this->actor('did:plc:bob', [new AtprotoLabel('spam', 'did:plc:labeler')]),
			$this->actor('did:plc:carol'),
		], null);

		// No labeler service wired: labelled results cannot be judged.
		$page = $this->service()->posts('alice', 'hello');
		self::assertSame(['plain'], array_map(static fn (AtprotoTimelineItem $item): string => $item->text, $page->items));

		$actors = $this->service()->actors('alice', 'bob');
		self::assertSame(['did:plc:carol'], array_column($actors->actors, 'did'));

		// A wired labeler service whose viewer cannot be resolved fails the
		// same way.
		$orphaned = new AtprotoSearchService(
			$this->accounts(),
			$this->reader,
			null,
			new AtprotoLabelerService(new InMemoryAtprotoAccountResolver(), new InMemoryAtprotoLabelerRepository(), $this->clock),
		);
		$page = $orphaned->posts('alice', 'hello');
		self::assertSame(['plain'], array_map(static fn (AtprotoTimelineItem $item): string => $item->text, $page->items));
	}

	public function testTheViewerLabelPolicyHidesAndMarksPostsAndActors(): void
	{
		$labelers = $this->labelerService();
		$labelers->subscribe('alice', 'did:plc:labeler');
		$labelers->setPreference('alice', 'spam', 'hide');
		$labelers->setPreference('alice', 'gore', 'warn');
		$labelers->setPreference('alice', 'ignore-me', 'ignore');

		$this->reader->postPage = new AtprotoTimelinePage([
			$this->post('at://did:plc:bob/app.bsky.feed.post/1', 'hidden', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
			$this->post('at://did:plc:bob/app.bsky.feed.post/2', 'warned', [
				new AtprotoLabel('gore', 'did:plc:labeler'),
			]),
			$this->post('at://did:plc:bob/app.bsky.feed.post/3', 'ignored', [
				new AtprotoLabel('ignore-me', 'did:plc:labeler'),
			]),
			$this->post('at://did:plc:bob/app.bsky.feed.post/4', 'unsubscribed', [
				new AtprotoLabel('spam', 'did:plc:stranger'),
			]),
			$this->post('at://did:plc:bob/app.bsky.feed.post/5', 'plain'),
		], null);
		$this->reader->actorPage = new AtprotoActorSearchPage([
			$this->actor('did:plc:bob', [new AtprotoLabel('spam', 'did:plc:labeler')]),
			$this->actor('did:plc:carol', [new AtprotoLabel('gore', 'did:plc:labeler')]),
			$this->actor('did:plc:dave'),
		], null);

		$page = $this->service(labelers: $labelers)->posts('alice', 'hello');
		$items = array_column($page->items, null, 'text');

		self::assertArrayNotHasKey('hidden', $items);
		self::assertSame(AtprotoLabelAction::Warn, $items['warned']->labelVerdict?->action);
		self::assertCount(1, $items['warned']->labelVerdict?->labels);
		self::assertSame(AtprotoLabelAction::Ignore, $items['ignored']->labelVerdict?->action);
		self::assertNull($items['unsubscribed']->labelVerdict);
		self::assertNull($items['plain']->labelVerdict);

		$actors = $this->service(labelers: $labelers)->actors('alice', 'bob');
		$byDid = array_column($actors->actors, null, 'did');

		self::assertArrayNotHasKey('did:plc:bob', $byDid);
		self::assertSame(AtprotoLabelAction::Warn, $byDid['did:plc:carol']->labelVerdict?->action);
		self::assertNull($byDid['did:plc:dave']->labelVerdict);
	}

	public function testResultsFailClosedWhenTheHostBlocksTheLabeler(): void
	{
		$labelers = $this->labelerService();
		$labelers->subscribe('alice', 'did:plc:labeler');
		$labelers->setPreference('alice', 'spam', 'warn');

		$this->reader->postPage = new AtprotoTimelinePage([
			$this->post('at://did:plc:bob/app.bsky.feed.post/1', 'labelled', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
		], null);
		$this->reader->actorPage = new AtprotoActorSearchPage([
			$this->actor('did:plc:bob', [new AtprotoLabel('spam', 'did:plc:labeler')]),
		], null);

		$moderation = new class implements AtprotoModerationPolicy {
			public function allowsAuthor(string $did): bool
			{
				return true;
			}

			public function allowsLabel(AtprotoLabel $label): bool
			{
				return $label->labelerDid !== 'did:plc:labeler';
			}
		};

		$service = $this->service(moderation: $moderation, labelers: $labelers);
		self::assertSame([], $service->posts('alice', 'hello')->items);
		self::assertSame([], $service->actors('alice', 'bob')->actors);
	}

	public function testTheHostAuthorPolicyStillApplies(): void
	{
		$moderation = new class implements AtprotoModerationPolicy {
			public function allowsAuthor(string $did): bool
			{
				return $did !== 'did:plc:blocked';
			}

			public function allowsLabel(AtprotoLabel $label): bool
			{
				return true;
			}
		};

		$this->reader->postPage = new AtprotoTimelinePage([
			$this->post('at://did:plc:bob/app.bsky.feed.post/1', 'visible'),
			$this->post('at://did:plc:blocked/app.bsky.feed.post/2', 'blocked', [], 'did:plc:blocked'),
		], null);
		$this->reader->actorPage = new AtprotoActorSearchPage([
			$this->actor('did:plc:bob'),
			$this->actor('did:plc:blocked'),
		], null);

		$service = $this->service(moderation: $moderation);
		$page = $service->posts('alice', 'hello');
		self::assertSame(['visible'], array_map(static fn (AtprotoTimelineItem $item): string => $item->text, $page->items));

		$actors = $service->actors('alice', 'bob');
		self::assertSame(['did:plc:bob'], array_column($actors->actors, 'did'));
	}

	private function post(string $uri, string $text, array $labels = [], ?string $authorDid = null): AtprotoTimelineItem
	{
		return new AtprotoTimelineItem(
			uri: $uri,
			cid: 'cid-' . $uri,
			authorDid: $authorDid ?? 'did:plc:bob',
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

	private function actor(string $did, array $labels = []): AtprotoActorSearchResult
	{
		return new AtprotoActorSearchResult(
			did: $did,
			handle: 'bob.test',
			displayName: null,
			description: null,
			avatar: null,
			indexedAt: null,
			followersCount: null,
			followsCount: null,
			postsCount: null,
			labels: $labels,
		);
	}

	private function service(
		?AtprotoAccountResolver $accounts = null,
		?AtprotoModerationPolicy $moderation = null,
		?AtprotoLabelerService $labelers = null,
	): AtprotoSearchService {
		return new AtprotoSearchService(
			$accounts ?? $this->accounts(),
			$this->reader,
			$moderation,
			$labelers,
		);
	}

	private function accounts(): AtprotoAccountResolver
	{
		return new InMemoryAtprotoAccountResolver([
			'alice' => new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token'),
		]);
	}

	private function labelerService(): AtprotoLabelerService
	{
		return new AtprotoLabelerService($this->accounts(), new InMemoryAtprotoLabelerRepository(), $this->clock);
	}
}

/**
 * Scripted AppView search reader: canned pages, recorded calls.
 */
final class FakeSearchReader implements AtprotoSearchReader
{
	public ?AtprotoTimelinePage $postPage = null;

	public ?AtprotoActorSearchPage $actorPage = null;

	public ?AtprotoAccount $lastAccount = null;

	public string $lastQuery = '';

	public int $lastLimit = 0;

	public ?string $lastCursor = null;

	public string $lastSort = '';

	public string $lastActorQuery = '';

	public int $lastActorLimit = 0;

	public ?string $lastActorCursor = null;

	public function searchPosts(
		AtprotoAccount $account,
		string $query,
		int $limit = AtprotoSearchReader::DEFAULT_LIMIT,
		?string $cursor = null,
		string $sort = AtprotoSearchReader::SORT_TOP,
	): AtprotoTimelinePage {
		$this->lastAccount = $account;
		$this->lastQuery = $query;
		$this->lastLimit = $limit;
		$this->lastCursor = $cursor;
		$this->lastSort = $sort;

		return $this->postPage ?? new AtprotoTimelinePage([], null);
	}

	public function searchActors(
		AtprotoAccount $account,
		string $query,
		int $limit = AtprotoSearchReader::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoActorSearchPage {
		$this->lastAccount = $account;
		$this->lastActorQuery = $query;
		$this->lastActorLimit = $limit;
		$this->lastActorCursor = $cursor;

		return $this->actorPage ?? new AtprotoActorSearchPage([], null);
	}
}
