<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoEvent;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventKind;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventPage;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventProvenance;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingKind;
use AlohaSocial\Core\Domain\Atproto\AtprotoRecordOperation;
use AlohaSocial\Core\Domain\Atproto\AllowAllAtprotoContent;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPendingEventRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Atproto\AtprotoSyncService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeAtprotoEventSource;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Ingestion provenance boundaries: destructive claims from an unverified
 * relay hint are queued instead of applied, only an authoritative re-check
 * confirms them, and stale claims are reconciled without ever purging on the
 * hint alone.
 */
final class AtprotoSyncTrustTest extends TestCase
{
	private const DID = 'did:plc:alice';

	private FrozenClock $clock;

	private InMemoryAtprotoInboundRepository $store;

	private InMemoryAtprotoPendingEventRepository $pending;

	private FakeAtprotoEventSource $source;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock($this->at('2026-11-15T12:00:00Z'));
		$this->store = new InMemoryAtprotoInboundRepository();
		$this->pending = new InMemoryAtprotoPendingEventRepository();
		$this->source = new FakeAtprotoEventSource('relay', []);
		$this->source->provenance = AtprotoEventProvenance::Unverified;
	}

	public function testAnUnverifiedDeleteHintDoesNotTombstoneButIsQueued(): void
	{
		$service = $this->service();
		$this->seedPost($service);

		$this->source->append([new AtprotoEventPage([$this->deleteEvent('a', 3)], null)]);
		$result = $service->sync();

		self::assertSame(0, $result->applied);
		self::assertSame(1, $result->skipped);
		self::assertFalse($this->store->record('relay', $this->uri('a'))?->deleted);
		self::assertCount(1, $this->pending->pending(10));
		self::assertSame(AtprotoPendingKind::RecordDelete, $this->pending->pending(10)[0]->kind);
	}

	public function testAnUnverifiedDeleteForAnUnknownRecordIsQueuedButAppliesNothing(): void
	{
		$service = $this->service();

		$this->source->append([new AtprotoEventPage([$this->deleteEvent('ghost', 1)], null)]);
		$result = $service->sync();

		self::assertSame(1, $result->skipped);
		self::assertNull($this->store->record('relay', $this->uri('ghost')));
		self::assertCount(1, $this->pending->pending(10));
	}

	public function testAVerifiedDeleteTombstonesImmediately(): void
	{
		$service = $this->service();
		$this->seedPost($service);
		$this->source->provenance = AtprotoEventProvenance::AppView;

		$this->source->append([new AtprotoEventPage([$this->deleteEvent('a', 3)], null)]);
		$result = $service->sync();

		self::assertSame(1, $result->applied);
		self::assertSame(1, $result->deleted);
		self::assertTrue($this->store->record('relay', $this->uri('a'))?->deleted);
		self::assertSame([], $this->pending->pending(10));
	}

	public function testAnUnverifiedAccountTakedownDoesNotPurgeButIsQueued(): void
	{
		$service = $this->service();
		$this->seedPost($service);

		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(3, null, false, AtprotoAccountStatus::Takedown),
		], null)]);
		$result = $service->sync();

		self::assertSame(0, $result->applied);
		self::assertSame(0, $result->deleted);
		self::assertTrue($this->store->account('relay', self::DID)?->active ?? false);
		self::assertNotNull($this->store->record('relay', $this->uri('a')));
		self::assertCount(1, $this->pending->pending(10));
		self::assertSame(AtprotoPendingKind::AccountUnavailable, $this->pending->pending(10)[0]->kind);
	}

	public function testARejectedLabelUpdateFromAnUnverifiedSourceDoesNotTombstone(): void
	{
		$service = $this->service(new DenyingLabelPolicy());
		$this->seedPost($service);

		$update = $this->postEvent('a', 3, $this->post('blocked update', '2026-11-15T11:00:00Z'));
		$update = new AtprotoEvent(
			$update->source, $update->kind, $update->did, $update->receivedAt,
			operation: AtprotoRecordOperation::Update, collection: $update->collection, rkey: $update->rkey,
			cid: 'cid-a2', rev: '3ka2', sequence: 3, record: $update->record,
			labels: [new AtprotoLabel('spam', 'did:plc:bad-labeler')],
		);
		$this->source->append([new AtprotoEventPage([$update], null)]);
		$result = $service->sync();

		self::assertSame(0, $result->deleted);
		self::assertFalse($this->store->record('relay', $this->uri('a'))?->deleted);
		self::assertCount(1, $this->pending->pending(10));
	}

	public function testReconcileAppliesOnlyConfirmedClaims(): void
	{
		$service = $this->service();
		$this->seedPost($service);

		$this->source->append([new AtprotoEventPage([
			$this->deleteEvent('a', 3),
			$this->accountEvent(4, null, false, AtprotoAccountStatus::Takedown),
		], null)]);
		$service->sync();
		self::assertCount(2, $this->pending->pending(10));

		// Nothing confirmed yet: both claims are retained with bumped attempts.
		$denied = $service->reconcilePending();
		self::assertSame(0, $denied->applied);
		self::assertSame(2, $denied->retained);
		self::assertFalse($this->store->record('relay', $this->uri('a'))?->deleted);
		self::assertNotNull($this->store->record('relay', $this->uri('a')));

		// The authoritative re-check confirms only the record delete.
		$verifier = new class implements \AlohaSocial\Core\Domain\Atproto\AtprotoDestructiveVerifier {
			public function confirmsRecordDelete(string $source, string $did, string $collection, string $rkey, ?string $cid): bool
			{
				return $rkey === 'a';
			}

			public function confirmsAccountUnavailable(string $source, string $did): bool
			{
				return false;
			}
		};
		$service = $this->service(verifier: $verifier);
		$result = $service->reconcilePending();

		self::assertSame(1, $result->applied);
		self::assertSame(1, $result->retained);
		self::assertTrue($this->store->record('relay', $this->uri('a'))?->deleted);
		// The account takedown stays queued and the account is untouched.
		self::assertNotNull($this->store->record('relay', $this->uri('a')));
		$remaining = $this->pending->pending(10);
		self::assertCount(1, $remaining);
		self::assertSame(AtprotoPendingKind::AccountUnavailable, $remaining[0]->kind);
		self::assertSame(2, $remaining[0]->attempts);
	}

	public function testAConfirmedAccountTakedownPurgesRecords(): void
	{
		$service = $this->service();
		$this->seedPost($service);

		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(3, null, false, AtprotoAccountStatus::Takedown),
		], null)]);
		$service->sync();

		$verifier = new class implements \AlohaSocial\Core\Domain\Atproto\AtprotoDestructiveVerifier {
			public function confirmsRecordDelete(string $source, string $did, string $collection, string $rkey, ?string $cid): bool
			{
				return false;
			}

			public function confirmsAccountUnavailable(string $source, string $did): bool
			{
				return true;
			}
		};
		$service = $this->service(verifier: $verifier);
		$result = $service->reconcilePending();

		self::assertSame(1, $result->applied);
		self::assertSame(0, $result->retained);
		self::assertSame([], $this->pending->pending(10));
		self::assertNull($this->store->record('relay', $this->uri('a')));
		self::assertFalse($this->store->account('relay', self::DID)?->active);
	}

	public function testAnExpiredLabelDoesNotGateAnUnverifiedSource(): void
	{
		$service = $this->service(new DenyingLabelPolicy());
		$expired = new AtprotoLabel(
			'spam',
			'did:plc:bad-labeler',
			expiresAt: new DateTimeImmutable('2026-11-15T11:00:00Z'),
		);

		$this->source->append([new AtprotoEventPage([
			$this->labelledPostEvent('a', 1, $expired),
		], null)]);
		$result = $service->sync();

		self::assertSame(1, $result->applied);
		self::assertNotNull($this->store->record('relay', $this->uri('a')));
		self::assertSame([], $this->pending->pending(10));
	}

	public function testALabelScopedToAnotherRecordDoesNotGateThisOne(): void
	{
		$service = $this->service(new DenyingLabelPolicy());
		$elsewhere = new AtprotoLabel(
			'spam',
			'did:plc:bad-labeler',
			subject: 'at://did:plc:alice/app.bsky.feed.post/other',
		);

		$this->source->append([new AtprotoEventPage([
			$this->labelledPostEvent('a', 1, $elsewhere),
		], null)]);
		$result = $service->sync();

		self::assertSame(1, $result->applied);
		self::assertNotNull($this->store->record('relay', $this->uri('a')));
	}

	private function service(
		?\AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy $policy = null,
		?\AlohaSocial\Core\Domain\Atproto\AtprotoDestructiveVerifier $verifier = null,
	): AtprotoSyncService {
		return new AtprotoSyncService(
			$this->source,
			$this->store,
			$policy ?? new AllowAllAtprotoContent(),
			$this->clock,
			null,
			null,
			$this->pending,
			$verifier,
		);
	}

	private function seedPost(AtprotoSyncService $service): void
	{
		$this->source->provenance = AtprotoEventProvenance::AppView;
		$this->source->append([new AtprotoEventPage([
			$this->accountEvent(1, 'alice.test'),
			$this->postEvent('a', 2, $this->post('visible', '2026-11-15T10:00:00Z')),
		], null)]);
		$service->sync();
		$this->source->provenance = AtprotoEventProvenance::Unverified;
	}

	private function labelledPostEvent(string $rkey, int $sequence, AtprotoLabel $label): AtprotoEvent
	{
		$event = $this->postEvent($rkey, $sequence, $this->post('labelled', '2026-11-15T10:00:00Z'));

		return new AtprotoEvent(
			$event->source, $event->kind, $event->did, $event->receivedAt,
			operation: $event->operation, collection: $event->collection, rkey: $event->rkey,
			cid: $event->cid, rev: $event->rev, sequence: $event->sequence,
			record: $event->record, labels: [$label],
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
	 * @return array<string, mixed>
	 */
	private function post(string $text, string $createdAt): array
	{
		return [
			'$type' => 'app.bsky.feed.post',
			'text' => $text,
			'createdAt' => $createdAt,
		];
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

/**
 * Denies the `spam` label from `did:plc:bad-labeler` only.
 */
final class DenyingLabelPolicy implements \AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy
{
	public function allowsAuthor(string $did): bool
	{
		return true;
	}

	public function allowsLabel(AtprotoLabel $label): bool
	{
		return !($label->value === 'spam' && $label->labelerDid === 'did:plc:bad-labeler');
	}
}
