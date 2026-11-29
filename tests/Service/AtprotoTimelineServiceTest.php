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
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineItem;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelinePage;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineReader;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\Atproto\AtprotoTimelineService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_column;

final class AtprotoTimelineServiceTest extends TestCase
{
	private FakeTimelineReader $reader;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->reader = new FakeTimelineReader();
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testTimelineReadsAsTheResolvedIdentityAndKeepsTheCursor(): void
	{
		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'clean'),
		], 'page-2');

		$page = $this->service()->timeline('alice', limit: 10, cursor: 'page-1');

		self::assertSame('page-2', $page->cursor);
		self::assertCount(1, $page->items);
		self::assertSame('clean', $page->items[0]->text);
		self::assertSame('did:plc:alice', $this->reader->lastAccount?->did);
		self::assertSame(10, $this->reader->lastLimit);
		self::assertSame('page-1', $this->reader->lastCursor);
	}

	public function testAnUnlinkedUserCannotReadATimeline(): void
	{
		$this->expectException(AtprotoAccountNotConnectedException::class);

		$this->service()->timeline('mallory');
	}

	public function testWithoutAnAppViewReaderTheTimelineIsNotConfigured(): void
	{
		$service = new AtprotoTimelineService($this->accounts(), null, null);

		$this->expectException(AtprotoNotConfiguredException::class);

		$service->timeline('alice');
	}

	public function testLabelledItemsFailClosedWithoutALabelerService(): void
	{
		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'labelled', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/2', 'plain'),
		], null);

		// No labeler service wired: the labelled item cannot be judged.
		$page = $this->service()->timeline('alice');
		self::assertSame(['plain'], array_map(static fn (AtprotoTimelineItem $item): string => $item->text, $page->items));

		// A wired labeler service whose viewer cannot be resolved fails the
		// same way.
		$orphaned = new AtprotoTimelineService(
			$this->accounts(),
			$this->reader,
			null,
			new AtprotoLabelerService(new InMemoryAtprotoAccountResolver(), new InMemoryAtprotoLabelerRepository(), $this->clock),
		);
		$page = $orphaned->timeline('alice');
		self::assertSame(['plain'], array_map(static fn (AtprotoTimelineItem $item): string => $item->text, $page->items));
	}

	public function testTheViewerLabelPolicyHidesAndMarksItems(): void
	{
		$labelers = $this->labelerService();
		$labelers->subscribe('alice', 'did:plc:labeler');
		$labelers->setPreference('alice', 'spam', 'hide');
		$labelers->setPreference('alice', 'gore', 'warn');
		$labelers->setPreference('alice', 'ignore-me', 'ignore');

		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'hidden', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/2', 'warned', [
				new AtprotoLabel('gore', 'did:plc:labeler'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/3', 'ignored', [
				new AtprotoLabel('ignore-me', 'did:plc:labeler'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/4', 'unsubscribed', [
				new AtprotoLabel('spam', 'did:plc:stranger'),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/5', 'expired', [
				new AtprotoLabel('spam', 'did:plc:labeler', false, null, Time::parse('2026-01-01T00:00:00Z')),
			]),
			$this->item('at://did:plc:bob/app.bsky.feed.post/6', 'plain'),
		], null);

		$page = $this->service(labelers: $labelers)->timeline('alice');
		$items = array_column($page->items, null, 'text');

		self::assertArrayNotHasKey('hidden', $items);
		self::assertSame(AtprotoLabelAction::Warn, $items['warned']->labelVerdict?->action);
		self::assertCount(1, $items['warned']->labelVerdict?->labels);
		self::assertSame(AtprotoLabelAction::Ignore, $items['ignored']->labelVerdict?->action);
		self::assertCount(1, $items['ignored']->labelVerdict?->labels);

		// Labels from an unsubscribed labeler and expired labels produce no verdict.
		self::assertNull($items['unsubscribed']->labelVerdict);
		self::assertNull($items['expired']->labelVerdict);
		self::assertNull($items['plain']->labelVerdict);
	}

	public function testItemsFailClosedWhenTheHostBlocksTheLabeler(): void
	{
		$labelers = $this->labelerService();
		$labelers->subscribe('alice', 'did:plc:labeler');
		$labelers->setPreference('alice', 'spam', 'warn');

		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'labelled', [
				new AtprotoLabel('spam', 'did:plc:labeler'),
			]),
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

		$page = $this->service(moderation: $moderation, labelers: $labelers)->timeline('alice');

		self::assertSame([], $page->items);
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

		$this->reader->page = new AtprotoTimelinePage([
			$this->item('at://did:plc:bob/app.bsky.feed.post/1', 'visible', [], 'did:plc:bob'),
			$this->item('at://did:plc:blocked/app.bsky.feed.post/2', 'blocked', [], 'did:plc:blocked'),
		], null);

		$page = $this->service(moderation: $moderation)->timeline('alice');

		self::assertSame(['visible'], array_map(static fn (AtprotoTimelineItem $item): string => $item->text, $page->items));
	}

	private function item(string $uri, string $text, array $labels = [], ?string $authorDid = null): AtprotoTimelineItem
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

	private function service(
		?AtprotoAccountResolver $accounts = null,
		?AtprotoModerationPolicy $moderation = null,
		?AtprotoLabelerService $labelers = null,
	): AtprotoTimelineService {
		return new AtprotoTimelineService(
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
 * Scripted AppView timeline reader: canned page, recorded calls.
 */
final class FakeTimelineReader implements AtprotoTimelineReader
{
	public ?AtprotoTimelinePage $page = null;

	public ?AtprotoAccount $lastAccount = null;

	public int $lastLimit = 0;

	public ?string $lastCursor = null;

	public function getTimeline(
		AtprotoAccount $account,
		int $limit = AtprotoTimelineReader::DEFAULT_LIMIT,
		?string $cursor = null,
	): AtprotoTimelinePage {
		$this->lastAccount = $account;
		$this->lastLimit = $limit;
		$this->lastCursor = $cursor;

		return $this->page ?? new AtprotoTimelinePage([], null);
	}
}
