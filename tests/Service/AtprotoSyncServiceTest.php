<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoEvent;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventKind;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventPage;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoRecordOperation;
use AlohaSocial\Core\Domain\Atproto\AtprotoSourceStatus;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoLabelerRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\Atproto\AtprotoSyncException;
use AlohaSocial\Core\Service\Atproto\AtprotoSyncService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\DenyingAtprotoModerationPolicy;
use AlohaSocial\Core\Tests\Support\FakeAtprotoEventSource;
use AlohaSocial\Core\Tests\Support\FixedAtprotoBlobUrlBuilder;
use DateTimeImmutable;
use RuntimeException;
use PHPUnit\Framework\TestCase;

final class AtprotoSyncServiceTest extends TestCase
{
	private const DID = 'did:plc:alice';

	private FrozenClock $clock;

	private InMemoryAtprotoInboundRepository $store;

	private FakeAtprotoEventSource $source;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock($this->at('2026-11-15T12:00:00Z'));
		$this->store = new InMemoryAtprotoInboundRepository();
		$this->source = new FakeAtprotoEventSource('relay', []);
	}

	public function testARecordCommitIsStoredAndProjectedWithAHandleReplyAndImage(): void
	{
		$replyUri = $this->uri('a');
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$this->postEvent('a', 2, $this->post('hello from bsky', '2026-11-15T10:00:00Z')),
			$this->postEvent('b', 3, $this->post(
				'with an image',
				'2026-11-15T11:00:00Z',
				[
					'root' => ['uri' => $replyUri, 'cid' => 'cid-a'],
					'parent' => ['uri' => $replyUri, 'cid' => 'cid-a'],
				],
				[
					'$type' => 'app.bsky.embed.images',
					'images' => [[
						'image' => [
							'$type' => 'blob',
							'ref' => ['$link' => 'bafyimage'],
							'mimeType' => 'image/jpeg',
							'size' => 123,
						],
						'alt' => 'a blue square',
						'aspectRatio' => ['width' => 10, 'height' => 20],
					]],
				],
			)),
		], 'cursor-1')]);

		$service = $this->service(blobs: new FixedAtprotoBlobUrlBuilder());
		$result = $service->sync(50);

		self::assertSame(3, $result->applied);
		self::assertSame('cursor-1', $result->checkpoint->cursor);
		self::assertSame(3, $result->checkpoint->lastSequence);
		self::assertTrue($result->status->isFresh());

		$page = $service->feed(self::DID, 10);
		self::assertCount(2, $page->posts);
		self::assertSame('with an image', $page->posts[0]->text);
		self::assertSame('alice.test', $page->posts[0]->handle);
		self::assertSame($replyUri, $page->posts[0]->replyToUri);
		self::assertSame('https://cdn.example/' . rawurlencode(self::DID) . '/bafyimage', $page->posts[0]->images[0]['url']);
		self::assertSame('a blue square', $page->posts[0]->images[0]['alt']);
		self::assertSame(10, $page->posts[0]->images[0]['width']);
	}

	public function testRepeatedAndOutOfOrderEventsAreIdempotent(): void
	{
		$service = $this->service();
		$event = $this->postEvent('a', 1, $this->post('one', '2026-11-15T10:00:00Z'));
		$this->source->append([new AtprotoEventPage([$event], null)]);

		self::assertSame(1, $service->sync()->applied);
		self::assertSame(0, $service->sync()->applied);
		self::assertSame(1, $this->store->record('relay', $event->uri())?->sequence);

		$this->source->append([new AtprotoEventPage([
			$this->postEvent('b', 3, $this->post('three', '2026-11-15T12:00:00Z')),
			$this->postEvent('c', 2, $this->post('two', '2026-11-15T11:00:00Z')),
		], null)]);

		$result = $service->sync();
		self::assertSame(2, $result->applied);
		self::assertSame(0, $result->skipped);
		self::assertNotNull($this->store->record('relay', $this->uri('b')));
		self::assertNotNull($this->store->record('relay', $this->uri('c')));
	}

	public function testASequenceGapRequestsReconciliationAndBackfillClearsIt(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('one', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();

		$this->source->append([new AtprotoEventPage([
			$this->postEvent('b', 3, $this->post('three', '2026-11-15T12:00:00Z')),
		], 'cursor-3', true, true)]);
		$gapped = $service->sync();
		self::assertTrue($gapped->reconcileRequired());
		self::assertNotNull($this->store->record('relay', $this->uri('b')));

		$this->source->append([new AtprotoEventPage([], null, false)]);
		$backfill = $service->backfill();

		self::assertTrue($backfill->reachedEnd);
		self::assertFalse($backfill->reconcileRequired());
	}

	public function testFilteredSequenceJumpsDoNotImplyMissingEvents(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('one', '2026-11-15T10:00:00Z')),
		], 'cursor-1')]);
		$service->sync();

		$this->source->append([new AtprotoEventPage([
			$this->postEvent('b', 900, $this->post('filtered events before me', '2026-11-15T11:00:00Z')),
		], 'cursor-900')]);
		$result = $service->sync();

		self::assertFalse($result->reconcileRequired());
		self::assertSame(900, $result->checkpoint->lastSequence);
		self::assertNotNull($this->store->record('relay', $this->uri('b')));
	}

	public function testDeleteBeforeCreateLeavesATombstoneAndALaterCreateRestoresThePost(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->deleteEvent('a', 1),
		], null)]);
		$service->sync();

		self::assertTrue($this->store->record('relay', $this->uri('a'))?->deleted);
		self::assertSame([], $service->feed(self::DID)->posts);

		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 2, $this->post('restored', '2026-11-15T11:00:00Z')),
		], null)]);
		$service->sync();

		self::assertSame('restored', $service->feed(self::DID)->posts[0]->text);
	}

	public function testARepeatedDeleteIsAnIdempotentNoOp(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([$this->deleteEvent('a', 1)], null)]);
		self::assertSame(1, $service->sync()->applied);

		$this->source->append([new AtprotoEventPage([$this->deleteEvent('a', 1)], null)]);
		$second = $service->sync();

		self::assertSame(0, $second->applied);
		self::assertSame(1, $second->skipped);
		self::assertTrue($this->store->record('relay', $this->uri('a'))?->deleted);
	}

	public function testAccountTakedownPurgesRecordsAndBlocksLaterRecordEvents(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$this->postEvent('a', 2, $this->post('visible', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();
		self::assertCount(1, $service->feed(self::DID)->posts);

		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(3, null, false, AtprotoAccountStatus::Takedown),
			$this->postEvent('b', 4, $this->post('should not appear', '2026-11-15T11:00:00Z')),
		], null)]);
		$result = $service->sync();

		self::assertSame(1, $result->deleted);
		self::assertSame([], $service->feed(self::DID)->posts);
		self::assertNull($this->store->record('relay', $this->uri('b')));
		self::assertFalse($this->store->account('relay', self::DID)?->active);
	}

	public function testAHandleCannotBeReboundToAnotherDID(): void
	{
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			new AtprotoEvent(
				'relay',
				AtprotoEventKind::Account,
				'did:plc:bob',
				$this->at('2026-11-15T10:01:00Z'),
				sequence: 2,
				active: true,
				accountStatus: AtprotoAccountStatus::Active,
				handle: 'alice.test',
			),
		], null)]);

		$result = $this->service()->sync();

		// The conflicting identity event is counted, not fatal: the handle
		// stays bound to the first DID and the page still completes.
		self::assertSame(1, $result->conflicted);
		self::assertSame(self::DID, $this->store->accountByHandle('relay', 'alice.test')?->did);
		self::assertNull($this->store->account('relay', 'did:plc:bob'));
	}

	public function testABlockedLabelerAndBlockedAuthorAreSkipped(): void
	{
		$policy = new DenyingAtprotoModerationPolicy([], ['did:plc:bad-labeler']);
		$service = $this->service($policy);

		$this->source->append([new AtprotoEventPage([
			new AtprotoEvent(
				'relay',
				AtprotoEventKind::Record,
				self::DID,
				$this->at('2026-11-15T10:00:00Z'),
				operation: AtprotoRecordOperation::Create,
				collection: 'app.bsky.feed.post',
				rkey: 'a',
				cid: 'cid-a',
				rev: '3ka',
				sequence: 1,
				record: $this->post('labelled', '2026-11-15T10:00:00Z'),
				labels: [new AtprotoLabel('spam', 'did:plc:bad-labeler')],
			),
		], null)]);

		$result = $service->sync();

		self::assertSame(0, $result->applied);
		self::assertSame(1, $result->skipped);
		self::assertNull($this->store->record('relay', $this->uri('a')));
	}

	public function testANegatedLabelFromABlockedLabelerDoesNotBypassPolicy(): void
	{
		$service = $this->service(new DenyingAtprotoModerationPolicy([], ['did:plc:bad-labeler']));
		$event = $this->postEvent('negated', 1, $this->post('hidden', '2026-11-15T10:00:00Z'));
		$event = new AtprotoEvent(
			$event->source, $event->kind, $event->did, $event->receivedAt,
			operation: $event->operation, collection: $event->collection, rkey: $event->rkey,
			cid: $event->cid, rev: $event->rev, sequence: $event->sequence,
			record: $event->record, labels: [new AtprotoLabel('spam', 'did:plc:bad-labeler', true)],
		);
		$this->source->append([new AtprotoEventPage([$event], null)]);

		$result = $service->sync();

		self::assertSame(1, $result->skipped);
		self::assertNull($this->store->record('relay', $this->uri('negated')));
	}

	public function testBlockedLabelUpdateTombstonesPreviouslyCachedRecord(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('visible', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();
		self::assertCount(1, $service->feed(self::DID)->posts);

		$update = $this->postEvent('a', 2, $this->post('blocked update', '2026-11-15T11:00:00Z'));
		$update = new AtprotoEvent(
			$update->source, $update->kind, $update->did, $this->at('2026-11-15T11:00:00Z'),
			operation: AtprotoRecordOperation::Update, collection: $update->collection, rkey: $update->rkey,
			cid: 'cid-a2', rev: '3ka2', sequence: 2, record: $update->record,
			labels: [new AtprotoLabel('spam', 'did:plc:bad-labeler')],
		);
		$this->source->append([new AtprotoEventPage([$update], null)]);
		$result = $this->service(new DenyingAtprotoModerationPolicy([], ['did:plc:bad-labeler']))->sync();

		self::assertSame(1, $result->deleted);
		self::assertTrue($this->store->record('relay', $this->uri('a'))?->deleted);
		self::assertSame([], $service->feed(self::DID)->posts);
	}

	public function testFeedHidesCachedPostsFromCurrentlyBlockedAuthor(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('cached', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();

		$page = $this->service(new DenyingAtprotoModerationPolicy([self::DID]))->feed(self::DID);

		self::assertSame([], $page->posts);
	}

	public function testAMaliciousExternalEmbedIsSkippedWithoutStoringTheRecord(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post(
				'look',
				'2026-11-15T10:00:00Z',
				null,
				[
					'$type' => 'app.bsky.embed.external',
					'external' => [
						'uri' => 'javascript:alert(1)',
						'title' => 'bad',
						'description' => 'bad',
					],
				],
			)),
		], null)]);

		$result = $service->sync();

		self::assertSame(1, $result->skipped);
		self::assertNull($this->store->record('relay', $this->uri('a')));
	}

	public function testAHandleConflictDoesNotBlockThePageOrTheCheckpoint(): void
	{
		$service = $this->service();
		$conflicting = new AtprotoEvent(
			'relay',
			AtprotoEventKind::Account,
			'did:plc:other',
			$this->at('2026-11-15T10:00:00Z'),
			sequence: 2,
			active: true,
			accountStatus: AtprotoAccountStatus::Active,
			handle: 'alice.test',
		);
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$conflicting,
			$this->postEvent('after', 3, $this->post('still applied', '2026-11-15T10:00:00Z')),
		], 'cursor-3')]);

		$result = $service->sync();

		self::assertSame(1, $result->conflicted);
		self::assertNotNull($this->store->record('relay', $this->uri('after')));
		self::assertSame('cursor-3', $this->store->checkpoint('relay')?->cursor);
		self::assertSame(self::DID, $this->store->accountByHandle('relay', 'alice.test')?->did);
	}

	public function testAForeignSourceEventDoesNotBlockThePageOrTheCheckpoint(): void
	{
		$service = $this->service();
		$foreign = new AtprotoEvent(
			'other-source',
			AtprotoEventKind::Record,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			operation: AtprotoRecordOperation::Create,
			collection: 'app.bsky.feed.post',
			rkey: 'foreign',
			cid: 'cid-foreign',
			rev: '3kforeign',
			sequence: 99,
			record: $this->post('foreign post', '2026-11-15T10:00:00Z'),
		);
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$foreign,
			$this->postEvent('after', 3, $this->post('still applied', '2026-11-15T10:00:00Z')),
		], 'cursor-3')]);

		$result = $service->sync();

		self::assertSame(1, $result->conflicted);
		self::assertNotNull($this->store->record('relay', $this->uri('after')));
		$checkpoint = $this->store->checkpoint('relay');
		self::assertSame('cursor-3', $checkpoint?->cursor);
		// The foreign sequence (99) belongs to another source's numbering
		// and must not become this source's high-water mark.
		self::assertSame(3, $checkpoint?->lastSequence);
	}

	public function testAMalformedRecordDoesNotBlockThePageOrTheCheckpoint(): void
	{
		// A collaborator rejecting one event with InvalidArgumentException
		// must count that event conflicted, not abort the whole page.
		$policy = new class () implements \AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy {
			public function allowsAuthor(string $did): bool
			{
				return true;
			}

			public function allowsLabel(AtprotoLabel $label): bool
			{
				throw new \InvalidArgumentException('label value rejected');
			}
		};
		$service = $this->service($policy);
		$labelled = new AtprotoEvent(
			'relay',
			AtprotoEventKind::Record,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			operation: AtprotoRecordOperation::Create,
			collection: 'app.bsky.feed.post',
			rkey: 'labelled',
			cid: 'cid-labelled',
			rev: '3klabelled',
			sequence: 2,
			record: $this->post('labelled post', '2026-11-15T10:00:00Z'),
			labels: [new AtprotoLabel('spam', 'did:plc:labeler')],
		);
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$labelled,
			$this->postEvent('after', 3, $this->post('still applied', '2026-11-15T10:00:00Z')),
		], 'cursor-3')]);

		$result = $service->sync();

		self::assertSame(1, $result->conflicted);
		self::assertNotNull($this->store->record('relay', $this->uri('after')));
		self::assertSame('cursor-3', $this->store->checkpoint('relay')?->cursor);
	}

	public function testASourceFailureMarksCachedPostsStaleWithoutHidingThem(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('cached', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();

		$this->source->failure = new RuntimeException('relay unavailable');
		try {
			$service->sync();
			self::fail('A failed source must throw.');
		} catch (AtprotoSyncException $exception) {
			self::assertSame(AtprotoSyncException::SOURCE_UNAVAILABLE, $exception->reason);
		}

		$status = $service->status();
		self::assertTrue($status->stale);
		self::assertSame('relay unavailable', $status->detail);

		$page = $service->feed(self::DID);
		self::assertTrue($page->status->stale);
		self::assertSame('cached', $page->posts[0]->text);
	}

	public function testASourceFailureStoresARedactedCheckpointError(): void
	{
		$service = $this->service();
		$this->source->failure = new RuntimeException(
			'connect https://user:hunter2@relay.example/stream?token=abc123 Authorization: Bearer sekret-token',
		);

		try {
			$service->sync();
			self::fail('A failed source must throw.');
		} catch (AtprotoSyncException $exception) {
			self::assertSame(AtprotoSyncException::SOURCE_UNAVAILABLE, $exception->reason);
		}

		$detail = $service->status()->detail;
		self::assertStringNotContainsString('hunter2', $detail);
		self::assertStringNotContainsString('abc123', $detail);
		self::assertStringNotContainsString('sekret-token', $detail);
		self::assertStringContainsString('https://relay.example/stream', $detail);
	}

	public function testStatusReportsANonLiveSourceHealth(): void
	{
		$service = $this->service();
		$this->source->sourceStatus = AtprotoSourceStatus::unavailable(
			'relay',
			$this->at('2026-11-15T11:59:00Z'),
			'maintenance',
		);

		$status = $service->status();

		self::assertSame(AtprotoSourceStatus::UNAVAILABLE, $status->label);
		self::assertSame('maintenance', $status->detail);
	}

	public function testBackfillSkipsPostsOlderThanItsRetentionWindowAndStopsAtTheEnd(): void
	{
		$service = $this->service();
		$this->source->append([
			new AtprotoEventPage([
				$this->postEvent('old', 1, $this->post('old', '2026-10-01T10:00:00Z')),
				$this->postEvent('new', 2, $this->post('new', '2026-11-14T10:00:00Z')),
			], 'cursor-2', true),
			new AtprotoEventPage([], null, false),
		]);

		$result = $service->backfill(10, 50, 30);

		self::assertSame(1, $result->applied);
		self::assertSame(1, $result->skipped);
		self::assertSame(2, $result->pages);
		self::assertTrue($result->reachedEnd);
		self::assertSame(['new'], array_map(
			static fn ($post): string => $post->text,
			$service->feed(self::DID)->posts,
		));
	}

	public function testFeedPaginationUsesAStableOpaqueCursor(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('one', '2026-11-15T10:00:00Z')),
			$this->postEvent('b', 2, $this->post('two', '2026-11-15T11:00:00Z')),
			$this->postEvent('c', 3, $this->post('three', '2026-11-15T12:00:00Z')),
		], null)]);
		$service->sync();

		$first = $service->feed(self::DID, 2);
		self::assertSame(['three', 'two'], array_map(static fn ($post): string => $post->text, $first->posts));
		self::assertNotNull($first->nextCursor);

		$second = $service->feed(self::DID, 2, $first->nextCursor);
		self::assertSame(['one'], array_map(static fn ($post): string => $post->text, $second->posts));
		self::assertNull($second->nextCursor);

		$this->expectException(AtprotoSyncException::class);
		$service->feed(self::DID, 2, 'not-a-cursor');
	}

	public function testAConflictingSequenceAndCIDIsNotApplied(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('one', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();

		$this->source->append([new AtprotoEventPage([
			$this->postEvent('a', 1, $this->post('changed', '2026-11-15T10:00:00Z'), 'cid-other'),
		], null)]);
		$result = $service->sync();

		self::assertSame(1, $result->conflicted);
		self::assertSame('one', $this->store->record('relay', $this->uri('a'))?->record['text']);
	}

	public function testAnEventFromAnotherSourceIsSkippedAsConflicted(): void
	{
		$this->source->append([new AtprotoEventPage([
			new AtprotoEvent(
				'jetstream',
				AtprotoEventKind::Record,
				self::DID,
				$this->at('2026-11-15T10:00:00Z'),
				operation: AtprotoRecordOperation::Create,
				collection: 'app.bsky.feed.post',
				rkey: 'a',
				cid: 'cid-a',
				sequence: 1,
				record: $this->post('wrong source', '2026-11-15T10:00:00Z'),
			),
		], null)]);

		// Previously this threw and wedged the checkpoint on the poison
		// page forever; now it counts conflicted and the page completes.
		$result = $this->service()->sync();

		self::assertSame(1, $result->conflicted);
		self::assertSame(0, $result->applied);
		self::assertNull($this->store->record('relay', $this->uri('a')));
	}

	public function testTheProfileProjectionResolvesLinksInThePinnedOrder(): void
	{
		$service = $this->service();
		$firstLink = $this->recordEvent('app.bsky.actor.link', 'link-b', 2, [
			'$type' => 'app.bsky.actor.link',
			'url' => 'https://b.example',
			'title' => 'Second',
			'createdAt' => '2026-11-15T09:00:00Z',
		], 'cid-link-b');
		$secondLink = $this->recordEvent('app.bsky.actor.link', 'link-a', 3, [
			'$type' => 'app.bsky.actor.link',
			'url' => 'https://a.example',
			'createdAt' => '2026-11-15T09:00:00Z',
		], 'cid-link-a');
		$profile = $this->recordEvent('app.bsky.actor.profile', 'self', 4, [
			'$type' => 'app.bsky.actor.profile',
			'displayName' => 'Alice',
			'createdAt' => '2026-11-15T09:00:00Z',
			// Display order is link-b first, then link-a.
			'links' => [
				['uri' => $firstLink->uri(), 'cid' => 'cid-link-b'],
				['uri' => $secondLink->uri(), 'cid' => 'cid-link-a'],
			],
		], 'cid-profile');

		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$firstLink,
			$secondLink,
			$profile,
		], null)]);
		$service->sync();

		$read = $service->profile(self::DID);

		self::assertNotNull($read);
		self::assertSame('Alice', $read->displayName);
		self::assertSame('alice.test', $read->handle);
		self::assertCount(2, $read->links);
		self::assertSame('https://b.example', $read->links[0]->url);
		self::assertSame('Second', $read->links[0]->title);
		self::assertSame('https://a.example', $read->links[1]->url);
		self::assertNull($read->links[1]->title);
	}

	public function testAProfileLinkWithAStaleCidIsDropped(): void
	{
		$service = $this->service();
		$link = $this->recordEvent('app.bsky.actor.link', 'link-a', 2, [
			'$type' => 'app.bsky.actor.link',
			'url' => 'https://a.example',
			'createdAt' => '2026-11-15T09:00:00Z',
		], 'cid-link-a');
		$profile = $this->recordEvent('app.bsky.actor.profile', 'self', 3, [
			'$type' => 'app.bsky.actor.profile',
			'createdAt' => '2026-11-15T09:00:00Z',
			'links' => [
				// The profile pins an older CID than the record now has.
				['uri' => $link->uri(), 'cid' => 'cid-stale'],
			],
		], 'cid-profile');

		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$link,
			$profile,
		], null)]);
		$service->sync();

		$read = $service->profile(self::DID);

		self::assertNotNull($read);
		self::assertSame([], $read->links);
	}

	public function testADeletedOrMissingProfileLinkIsDropped(): void
	{
		$service = $this->service();
		$link = $this->recordEvent('app.bsky.actor.link', 'link-a', 2, [
			'$type' => 'app.bsky.actor.link',
			'url' => 'https://a.example',
			'createdAt' => '2026-11-15T09:00:00Z',
		], 'cid-link-a');
		$profile = $this->recordEvent('app.bsky.actor.profile', 'self', 3, [
			'$type' => 'app.bsky.actor.profile',
			'createdAt' => '2026-11-15T09:00:00Z',
			'links' => [
				['uri' => $link->uri(), 'cid' => 'cid-link-a'],
				['uri' => 'at://' . self::DID . '/app.bsky.actor.link/never-seen', 'cid' => 'cid-missing'],
			],
		], 'cid-profile');

		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$link,
			$profile,
			new AtprotoEvent(
				'relay',
				AtprotoEventKind::Record,
				self::DID,
				$this->at('2026-11-15T10:05:00Z'),
				operation: AtprotoRecordOperation::Delete,
				collection: 'app.bsky.actor.link',
				rkey: 'link-a',
				rev: '3kdel',
				sequence: 4,
			),
		], null)]);
		$service->sync();

		$read = $service->profile(self::DID);

		self::assertNotNull($read);
		self::assertSame([], $read->links);
	}

	public function testTheProfileReadIsNullForAnUnknownOrBlockedAuthor(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$this->recordEvent('app.bsky.actor.profile', 'self', 2, [
				'$type' => 'app.bsky.actor.profile',
				'displayName' => 'Alice',
				'createdAt' => '2026-11-15T09:00:00Z',
			], 'cid-profile'),
		], null)]);
		$service->sync();

		self::assertNotNull($service->profile(self::DID));
		self::assertNull($service->profile('did:plc:nobody'));
		self::assertNull(
			$this->service(new DenyingAtprotoModerationPolicy([self::DID]))->profile(self::DID),
		);
	}

	public function testEventLabelsAreRetainedOnTheStoredRecord(): void
	{
		$service = $this->service();
		$subject = $this->uri('a');
		$this->source->append([new AtprotoEventPage([
			$this->labelledPostEvent('a', 1, [
				new AtprotoLabel('spam', 'did:plc:labeler'),
				new AtprotoLabel('gore', 'did:plc:labeler', true, $subject, $this->at('2027-01-01T00:00:00Z')),
			], 'cid-a'),
		], null)]);
		$service->sync();

		$stored = $this->store->record('relay', $subject);
		self::assertNotNull($stored);
		self::assertCount(2, $stored->labels);
		self::assertSame('spam', $stored->labels[0]->value);
		self::assertSame('did:plc:labeler', $stored->labels[0]->labelerDid);
		self::assertFalse($stored->labels[0]->negated);
		self::assertTrue($stored->labels[1]->negated);
		self::assertSame($subject, $stored->labels[1]->subject);
		self::assertSame('2027-01-01T00:00:00+00:00', $stored->labels[1]->expiresAt?->format(DATE_ATOM));

		// A later revision without labels clears the retained set.
		$this->source->append([new AtprotoEventPage([
			new AtprotoEvent(
				'relay',
				AtprotoEventKind::Record,
				self::DID,
				$this->at('2026-11-15T11:00:00Z'),
				operation: AtprotoRecordOperation::Update,
				collection: 'app.bsky.feed.post',
				rkey: 'a',
				cid: 'cid-a2',
				rev: '3ka2',
				sequence: 2,
				record: $this->post('updated', '2026-11-15T11:00:00Z'),
			),
		], null)]);
		$service->sync();

		self::assertSame([], $this->store->record('relay', $subject)?->labels);
	}

	public function testFeedFailsClosedForLabelledPostsWithoutAViewerContext(): void
	{
		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->labelledPostEvent('a', 1, [new AtprotoLabel('spam', 'did:plc:labeler')], 'cid-a'),
			$this->postEvent('b', 2, $this->post('plain', '2026-11-15T11:00:00Z'), 'cid-b'),
		], null)]);
		$service->sync();

		// No viewer named: the labelled post cannot be judged and is hidden.
		$page = $service->feed(self::DID);
		self::assertSame(['plain'], array_map(static fn ($post): string => $post->text, $page->posts));

		// A viewer without a linked AT identity fails closed the same way.
		$page = $service->feed(self::DID, 20, null, 'mallory');
		self::assertSame(['plain'], array_map(static fn ($post): string => $post->text, $page->posts));

		// A wired labeler service is not enough: the viewer still needs a
		// resolvable label policy.
		$page = $this->service(labelers: $this->labelerService())->feed(self::DID, 20, null, 'mallory');
		self::assertSame(['plain'], array_map(static fn ($post): string => $post->text, $page->posts));
	}

	public function testFeedAppliesTheViewerLabelVerdicts(): void
	{
		$labelers = $this->labelerService();
		$labelers->subscribe('alice', 'did:plc:labeler');
		$labelers->setPreference('alice', 'spam', 'warn');
		$labelers->setPreference('alice', 'gore', 'hide');
		$labelers->setPreference('alice', 'ignore-me', 'ignore');

		$service = $this->service(labelers: $labelers);
		$this->source->append([new AtprotoEventPage([
			$this->labelledPostEvent('warned', 1, [new AtprotoLabel('spam', 'did:plc:labeler')], 'cid-warned'),
			$this->labelledPostEvent('hidden', 2, [new AtprotoLabel('gore', 'did:plc:labeler')], 'cid-hidden'),
			$this->labelledPostEvent('ignored', 3, [new AtprotoLabel('ignore-me', 'did:plc:labeler')], 'cid-ignored'),
			$this->labelledPostEvent('unsubscribed', 4, [new AtprotoLabel('spam', 'did:plc:other')], 'cid-other'),
			$this->labelledPostEvent('expired', 5, [
				new AtprotoLabel('spam', 'did:plc:labeler', false, null, $this->at('2026-01-01T00:00:00Z')),
			], 'cid-expired'),
			$this->postEvent('plain', 6, $this->post('plain', '2026-11-15T12:00:00Z'), 'cid-plain'),
		], null)]);
		$service->sync();

		$page = $service->feed(self::DID, 20, null, 'alice');
		$posts = array_column($page->posts, null, 'text');

		self::assertArrayNotHasKey('hidden', $posts);

		self::assertSame(AtprotoLabelAction::Warn, $posts['warned']->labelVerdict?->action);
		self::assertCount(1, $posts['warned']->labelVerdict?->labels);
		self::assertSame(AtprotoLabelAction::Ignore, $posts['ignored']->labelVerdict?->action);
		self::assertCount(1, $posts['ignored']->labelVerdict?->labels);

		// Labels from an unsubscribed labeler and expired labels produce no verdict.
		self::assertNull($posts['unsubscribed']->labelVerdict);
		self::assertNull($posts['expired']->labelVerdict);
		self::assertNull($posts['plain']->labelVerdict);
	}

	public function testFeedHidesLabelledPostsWhenTheHostBlocksTheLabelerAfterSync(): void
	{
		$labelers = $this->labelerService();
		$labelers->subscribe('alice', 'did:plc:labeler');

		$service = $this->service();
		$this->source->append([new AtprotoEventPage([
			$this->labelledPostEvent('a', 1, [new AtprotoLabel('spam', 'did:plc:labeler')], 'cid-a'),
		], null)]);
		$service->sync();

		// The host policy tightened after the record was stored: the cached
		// label is re-checked at read and the post fails closed.
		$blocked = $this->service(
			new DenyingAtprotoModerationPolicy([], ['did:plc:labeler']),
			labelers: $labelers,
		);
		self::assertSame([], $blocked->feed(self::DID, 20, null, 'alice')->posts);
	}

	public function testProfileFailsClosedAndAppliesTheViewerLabelVerdicts(): void
	{
		$profileUri = 'at://' . self::DID . '/app.bsky.actor.profile/self';
		$profile = $this->recordEvent('app.bsky.actor.profile', 'self', 1, [
			'$type' => 'app.bsky.actor.profile',
			'displayName' => 'Alice',
			'createdAt' => '2026-11-15T09:00:00Z',
		], 'cid-profile');
		$profile = new AtprotoEvent(
			$profile->source, $profile->kind, $profile->did, $profile->receivedAt,
			operation: $profile->operation, collection: $profile->collection, rkey: $profile->rkey,
			cid: $profile->cid, rev: $profile->rev, sequence: $profile->sequence,
			record: $profile->record,
			labels: [new AtprotoLabel('spam', 'did:plc:labeler')],
		);

		$service = $this->service();
		$this->source->append([new AtprotoEventPage([$profile], null)]);
		$service->sync();

		self::assertNull($service->profile(self::DID));
		self::assertNull($service->profile(self::DID, 'mallory'));

		$warn = $this->labelerService();
		$warn->subscribe('alice', 'did:plc:labeler');
		$warn->setPreference('alice', 'spam', 'warn');
		$read = $this->service(labelers: $warn)->profile(self::DID, 'alice');
		self::assertNotNull($read);
		self::assertSame(AtprotoLabelAction::Warn, $read->labelVerdict?->action);

		$hide = $this->labelerService();
		$hide->subscribe('alice', 'did:plc:labeler');
		$hide->setPreference('alice', 'spam', 'hide');
		self::assertNull($this->service(labelers: $hide)->profile(self::DID, 'alice'));

		// An unsubscribed labeler leaves the profile readable and unjudged.
		$plain = $this->service(labelers: $this->labelerService())->profile(self::DID, 'alice');
		self::assertNotNull($plain);
		self::assertNull($plain->labelVerdict);
	}

	private function recordEvent(
		string $collection,
		string $rkey,
		int $sequence,
		array $record,
		?string $cid = null,
	): AtprotoEvent {
		return new AtprotoEvent(
			'relay',
			AtprotoEventKind::Record,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			operation: AtprotoRecordOperation::Create,
			collection: $collection,
			rkey: $rkey,
			cid: $cid ?? 'cid-' . $rkey,
			rev: '3k' . $rkey,
			sequence: $sequence,
			record: $record,
		);
	}

	private function service(
		?\AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy $policy = null,
		?\AlohaSocial\Core\Domain\Atproto\AtprotoBlobUrlBuilder $blobs = null,
		?AtprotoLabelerService $labelers = null,
	): AtprotoSyncService {
		return new AtprotoSyncService(
			$this->source,
			$this->store,
			$policy ?? new \AlohaSocial\Core\Domain\Atproto\AllowAllAtprotoContent(),
			$this->clock,
			null,
			$blobs,
			null,
			null,
			$labelers,
		);
	}

	private function labelerService(): AtprotoLabelerService
	{
		return new AtprotoLabelerService(
			new InMemoryAtprotoAccountResolver([
				'alice' => new AtprotoAccount('did:plc:viewer', 'viewer.test', 'https://pds.example', 'token'),
			]),
			new InMemoryAtprotoLabelerRepository(),
			$this->clock,
		);
	}

	/**
	 * @param list<AtprotoLabel> $labels
	 */
	private function labelledPostEvent(
		string $rkey,
		int $sequence,
		array $labels,
		?string $cid = null,
	): AtprotoEvent {
		return new AtprotoEvent(
			'relay',
			AtprotoEventKind::Record,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			operation: AtprotoRecordOperation::Create,
			collection: 'app.bsky.feed.post',
			rkey: $rkey,
			cid: $cid ?? 'cid-' . $rkey,
			rev: '3k' . $rkey,
			sequence: $sequence,
			record: $this->post($rkey, '2026-11-15T10:00:00Z'),
			labels: $labels,
		);
	}

	private function accountEvent(
		int $sequence,
		?string $handle,
		bool $active = true,
		AtprotoAccountStatus $status = AtprotoAccountStatus::Active,
	): AtprotoEvent {
		return new AtprotoEvent(
			'relay',
			AtprotoEventKind::Account,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			sequence: $sequence,
			active: $active,
			accountStatus: $status,
			handle: $handle,
		);
	}

	private function postEvent(string $rkey, int $sequence, array $record, ?string $cid = null): AtprotoEvent
	{
		return new AtprotoEvent(
			'relay',
			AtprotoEventKind::Record,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			operation: AtprotoRecordOperation::Create,
			collection: 'app.bsky.feed.post',
			rkey: $rkey,
			cid: $cid ?? 'cid-' . $rkey,
			rev: '3k' . $rkey,
			sequence: $sequence,
			record: $record,
		);
	}

	private function deleteEvent(string $rkey, int $sequence): AtprotoEvent
	{
		return new AtprotoEvent(
			'relay',
			AtprotoEventKind::Record,
			self::DID,
			$this->at('2026-11-15T10:00:00Z'),
			operation: AtprotoRecordOperation::Delete,
			collection: 'app.bsky.feed.post',
			rkey: $rkey,
			rev: '3k' . $rkey,
			sequence: $sequence,
		);
	}

	/**
	 * @param array{root: array{uri: string, cid: string}, parent: array{uri: string, cid: string}}|null $reply
	 * @param array<string, mixed>|null $embed
	 *
	 * @return array<string, mixed>
	 */
	private function post(string $text, string $createdAt, ?array $reply = null, ?array $embed = null): array
	{
		$record = [
			'$type' => 'app.bsky.feed.post',
			'text' => $text,
			'createdAt' => $createdAt,
		];

		if ($reply !== null) {
			$record['reply'] = $reply;
		}

		if ($embed !== null) {
			$record['embed'] = $embed;
		}

		return $record;
	}

	private function uri(string $rkey): string
	{
		return 'at://' . self::DID . '/app.bsky.feed.post/' . $rkey;
	}

	private function at(string $value): DateTimeImmutable
	{
		return new DateTimeImmutable($value);
	}
}
