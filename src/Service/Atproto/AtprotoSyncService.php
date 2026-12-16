<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoActorProfile;
use AlohaSocial\Core\Domain\Atproto\AtprotoBlobUrlBuilder;
use AlohaSocial\Core\Domain\Atproto\AtprotoDestructiveVerifier;
use AlohaSocial\Core\Domain\Atproto\AtprotoEvent;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventKind;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventPage;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventSource;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedPage;
use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelVerdict;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEvent;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingKind;
use AlohaSocial\Core\Domain\Atproto\AtprotoPostProjection;
use AlohaSocial\Core\Domain\Atproto\AtprotoProvenanceAware;
use AlohaSocial\Core\Domain\Atproto\AtprotoRecordOperation;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteRecord;
use AlohaSocial\Core\Domain\Atproto\AtprotoSourceStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncResult;
use AlohaSocial\Core\Domain\Atproto\AtprotoVerificationResult;
use AlohaSocial\Core\Domain\Atproto\AtprotoViewerLabelPolicy;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

use function array_is_list;
use function array_slice;
use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function is_array;
use function is_string;
use function max;
use function min;
use function rtrim;
use function str_repeat;
use function strcmp;
use function strlen;
use function strtr;

/**
 * Imports normalized AT Protocol events into a durable, queryable store.
 *
 * The transport is a host port. One page is pulled outside the transaction,
 * then all records and the checkpoint are committed together, so a crash
 * repeats a page instead of losing it. The source marks cursor discontinuity
 * for bounded reconciliation; event sequence gaps alone are not meaningful
 * when a source filters events. Reads use cached records and label their
 * freshness from the last sync outcome.
 */
final class AtprotoSyncService
{
	public const DEFAULT_LIMIT = 50;

	public const MAX_LIMIT = 100;

	public const DEFAULT_BACKFILL_PAGES = 10;

	public const MAX_BACKFILL_PAGES = 10;

	public const DEFAULT_BACKFILL_DAYS = 30;

	public const MAX_BACKFILL_DAYS = 3650;

	public function __construct(
		private readonly AtprotoEventSource $source,
		private readonly AtprotoInboundRepository $store,
		private readonly AtprotoModerationPolicy $moderation,
		private readonly Clock $clock,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?AtprotoBlobUrlBuilder $blobs = null,
		private readonly ?AtprotoPendingEventRepository $pendingEvents = null,
		private readonly ?AtprotoDestructiveVerifier $verifier = null,
		private readonly ?AtprotoLabelerService $labelers = null,
	) {
	}

	/**
	 * Pulls and applies one bounded page.
	 *
	 * @throws AtprotoSyncException when the source is unavailable, a source
	 *                              name does not match or the store fails
	 */
	public function sync(int $limit = self::DEFAULT_LIMIT): AtprotoSyncResult
	{
		return $this->runPage($this->limit($limit), null);
	}

	/**
	 * Pulls up to ten pages and skips posts older than the retention window.
	 *
	 * The bound is part of the contract: a relay that never ends cannot turn
	 * a backfill into an unbounded crawl. Account events and tombstones are
	 * still applied so a revocation is not lost because its timestamp is old.
	 */
	public function backfill(
		int $pages = self::DEFAULT_BACKFILL_PAGES,
		int $limit = self::DEFAULT_LIMIT,
		int $days = self::DEFAULT_BACKFILL_DAYS,
	): AtprotoSyncResult {
		$pages = max(1, min(self::MAX_BACKFILL_PAGES, $pages));
		$limit = $this->limit($limit);
		$days = max(1, min(self::MAX_BACKFILL_DAYS, $days));
		$cutoff = $this->clock->now()->modify('-' . $days . ' days');

		$applied = 0;
		$skipped = 0;
		$conflicted = 0;
		$deleted = 0;
		$done = 0;
		$reachedEnd = false;
		$result = null;

		for ($page = 0; $page < $pages; ++$page) {
			$result = $this->runPage($limit, $cutoff);
			++$done;
			$applied += $result->applied;
			$skipped += $result->skipped;
			$conflicted += $result->conflicted;
			$deleted += $result->deleted;
			$reachedEnd = $result->reachedEnd;
			if ($reachedEnd) {
				break;
			}
		}

		if ($result === null) {
			throw new AtprotoSyncException(
				AtprotoSyncException::SOURCE_UNAVAILABLE,
				'The AT Protocol source returned no page.',
			);
		}

		$checkpoint = $result->checkpoint;
		if ($reachedEnd) {
			$checkpoint = $checkpoint->withReconcileRequired(false, Time::toSecondPrecision($this->clock->now()));
			$this->store->saveCheckpoint($checkpoint);
		}

		return new AtprotoSyncResult(
			$result->source,
			$applied,
			$skipped,
			$conflicted,
			$deleted,
			$done,
			$reachedEnd,
			$checkpoint,
			$this->statusFor($checkpoint),
		);
	}

	public function status(): AtprotoSourceStatus
	{
		$stored = $this->statusFor($this->store->checkpoint($this->source->name()));

		try {
			$live = $this->source->status();
		} catch (Throwable) {
			return $stored->stale
				? $stored
				: AtprotoSourceStatus::stale(
					$this->source->name(),
					Time::toSecondPrecision($this->clock->now()),
					'The AT Protocol source status could not be read.',
				);
		}

		return $live->isFresh() ? $stored : $live;
	}

	/**
	 * Re-checks queued destructive hints against the authoritative verifier.
	 *
	 * Only a confirmed claim is applied — a record tombstone or an account
	 * purge — and only then is the queue row removed. Unconfirmed claims stay
	 * pending with their attempt count bumped, so a bounded pass can be run
	 * repeatedly without ever acting on the unverified hint itself. Without a
	 * wired verifier or queue every claim is retained: the importer fails
	 * closed rather than guessing.
	 */
	public function reconcilePending(int $limit = self::DEFAULT_LIMIT): AtprotoVerificationResult
	{
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$queue = $this->pendingEvents;
		$name = $this->source->name();

		if ($queue === null) {
			return new AtprotoVerificationResult($name, 0, 0);
		}

		$applied = 0;
		$retained = 0;
		$now = Time::toSecondPrecision($this->clock->now());

		$this->transactional(function () use ($queue, $limit, $now, &$applied, &$retained): void {
			foreach ($queue->pending($limit) as $event) {
				$confirmed = $this->verifier !== null && $this->confirm($event);
				$queue->recordAttempt($event->source, $event->kind, $event->subject(), $now);

				if (!$confirmed) {
					++$retained;
					continue;
				}

				$this->applyConfirmed($event);
				$queue->remove($event->source, $event->kind, $event->subject());
				++$applied;
			}
		});

		return new AtprotoVerificationResult($name, $applied, $retained);
	}

	/**
	 * Reads cached posts for one author without touching the network.
	 *
	 * Records that carry labels are judged by the viewer's
	 * {@see AtprotoViewerLabelPolicy}: `hide` drops the post, `warn` and
	 * `ignore` keep it with the resolved verdict attached for the host to
	 * serialize. When no viewer context can be resolved — no viewer named, no
	 * labeler service wired or the viewer has no linked AT identity — a
	 * labelled record fails closed and is not served; unlabelled records are
	 * unaffected.
	 */
	public function feed(
		string $did,
		int $limit = 20,
		?string $cursor = null,
		?string $viewerUserId = null,
		?string $viewerAccountDid = null,
	): AtprotoFeedPage {
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$checkpoint = $this->store->checkpoint($this->source->name());
		$status = $this->statusFor($checkpoint);

		[$beforePublishedAt, $beforeUri] = $cursor === null || $cursor === ''
			? [null, null]
			: $this->decodeCursor($cursor);

		$rows = $this->store->listRecords(
			$this->source->name(),
			$did,
			AtprotoPostProjection::COLLECTION,
			$limit + 1,
			$beforePublishedAt,
			$beforeUri,
		);
		if (!$this->moderation->allowsAuthor($did)) {
			return new AtprotoFeedPage([], null, $status, $checkpoint?->lastEventAt);
		}

		$hasMore = count($rows) > $limit;
		$rows = array_slice($rows, 0, $limit);
		$account = $this->store->account($this->source->name(), $did);
		$labelPolicy = $this->viewerLabelPolicy($viewerUserId, $viewerAccountDid);
		$posts = [];
		$last = $rows === [] ? null : $rows[count($rows) - 1];

		foreach ($rows as $row) {
			$post = AtprotoPostProjection::fromRecord($row, $this->blobs, $account?->handle);
			if ($post === null) {
				continue;
			}

			$verdict = $this->labelVerdict($row->labels, $row->uri, $row->did, $labelPolicy);
			if ($verdict === false) {
				continue;
			}

			if ($verdict instanceof AtprotoLabelVerdict && $verdict->labels !== []) {
				$post = $post->withLabelVerdict($verdict);
			}

			$posts[] = $post;
		}

		return new AtprotoFeedPage(
			$posts,
			$hasMore && $last !== null ? $this->encodeCursor($last) : null,
			$status,
			$checkpoint?->lastEventAt,
		);
	}

	/**
	 * Reads the cached profile of one author without touching the network.
	 *
	 * The profile record and every link record its ordered `links` field
	 * references are resolved from the inbound store; a link that was never
	 * synced, was deleted or no longer matches its pinned CID is dropped by
	 * the projection. Like `feed()` this serves cached state only and applies
	 * the host's author moderation policy.
	 */
	public function profile(
		string $did,
		?string $viewerUserId = null,
		?string $viewerAccountDid = null,
	): ?AtprotoActorProfile {
		if (!AtprotoIdentifiers::isDid($did) || !$this->moderation->allowsAuthor($did)) {
			return null;
		}

		$source = $this->source->name();
		$record = $this->store->record(
			$source,
			AtprotoIdentifiers::uri($did, AtprotoActorProfile::COLLECTION, 'self'),
		);
		if ($record === null) {
			return null;
		}

		$linkRecords = [];
		$refs = $record->record['links'] ?? null;
		if (is_array($refs)) {
			foreach ($refs as $ref) {
				$uri = is_array($ref) && !array_is_list($ref) ? ($ref['uri'] ?? null) : null;
				if (!is_string($uri) || !AtprotoIdentifiers::isAtUri($uri) || isset($linkRecords[$uri])) {
					continue;
				}

				$link = $this->store->record($source, $uri);
				if ($link !== null) {
					$linkRecords[$uri] = $link;
				}
			}
		}

		$account = $this->store->account($source, $did);

		$profile = AtprotoActorProfile::fromRecords($record, $linkRecords, $account?->handle);
		if ($profile === null) {
			return null;
		}

		$verdict = $this->labelVerdict(
			$record->labels,
			$record->uri,
			$record->did,
			$this->viewerLabelPolicy($viewerUserId, $viewerAccountDid),
		);
		if ($verdict === false) {
			return null;
		}

		if ($verdict instanceof AtprotoLabelVerdict && $verdict->labels !== []) {
			$profile = $profile->withLabelVerdict($verdict);
		}

		return $profile;
	}

	/**
	 * @throws AtprotoSyncException
	 */
	private function runPage(int $limit, ?DateTimeImmutable $notBefore): AtprotoSyncResult
	{
		$name = $this->source->name();
		$checkpoint = $this->store->checkpoint($name)
			?? AtprotoSyncCheckpoint::initial($name, Time::toSecondPrecision($this->clock->now()));

		try {
			$page = $this->source->pull($checkpoint->cursor, $limit);
		} catch (Throwable $exception) {
			$this->markFailed($checkpoint, $exception);

			throw new AtprotoSyncException(
				AtprotoSyncException::SOURCE_UNAVAILABLE,
				'The AT Protocol source could not be read.',
				$exception,
			);
		}

		try {
			return $this->transactional(fn (): AtprotoSyncResult => $this->applyPage($page, $checkpoint, $notBefore));
		} catch (AtprotoSyncException $exception) {
			$this->markFailed($checkpoint, $exception);

			throw $exception;
		} catch (Throwable $exception) {
			$this->markFailed($checkpoint, $exception);

			throw new AtprotoSyncException(
				AtprotoSyncException::STORE_FAILED,
				'The AT Protocol page could not be stored.',
				$exception,
			);
		}
	}

	private function applyPage(
		AtprotoEventPage $page,
		AtprotoSyncCheckpoint $checkpoint,
		?DateTimeImmutable $notBefore,
	): AtprotoSyncResult {
		$applied = 0;
		$skipped = 0;
		$conflicted = 0;
		$deleted = 0;
		$lastSequence = $checkpoint->lastSequence;
		$lastEventAt = $checkpoint->lastEventAt;
		$gap = $page->gapDetected;
		$name = $this->source->name();

		foreach ($page->events as $event) {
			if ($event->source !== $name) {
				// A foreign-source event is poison for this page only:
				// count it conflicted and move on. Throwing here would
				// roll the whole page back and re-pull it forever, since
				// the checkpoint never advances past a poison event. Its
				// sequence belongs to another source's numbering, so it
				// must not move lastSequence either.
				++$conflicted;
				continue;
			}

			if ($event->sequence !== null
				&& $lastSequence !== null
				&& $event->sequence < $lastSequence
				&& $event->kind === AtprotoEventKind::Account
			) {
				// Account events have no per-record revision to protect them from
				// an older identity/status update arriving after the current one.
				++$skipped;
				continue;
			}

			try {
				$outcome = $this->applyEvent($event, $notBefore);
			} catch (\InvalidArgumentException) {
				// Malformed relay data (an over-long CID, an invalid rkey,
				// a record the domain rejects) is poison for this event
				// only. Counting it conflicted keeps the checkpoint moving
				// instead of wedging the source on the same page forever;
				// infrastructure failures still abort and retry.
				++$conflicted;
				continue;
			}
			$applied += $outcome['applied'];
			$skipped += $outcome['skipped'];
			$conflicted += $outcome['conflicted'];
			$deleted += $outcome['deleted'];

			if ($event->sequence !== null) {
				$lastSequence = $lastSequence === null ? $event->sequence : max($lastSequence, $event->sequence);
			}

			if ($lastEventAt === null || $event->receivedAt > $lastEventAt) {
				$lastEventAt = $event->receivedAt;
			}
		}

		$checkpoint = $checkpoint->advanced(
			$page->cursor,
			$lastSequence,
			$lastEventAt,
			Time::toSecondPrecision($this->clock->now()),
			$checkpoint->reconcileRequired || $gap,
		);
		$this->store->saveCheckpoint($checkpoint);

		return new AtprotoSyncResult(
			$name,
			$applied,
			$skipped,
			$conflicted,
			$deleted,
			1,
			!$page->hasMore,
			$checkpoint,
			$this->statusFor($checkpoint),
		);
	}

	/**
	 * @return array{applied: int, skipped: int, conflicted: int, deleted: int}
	 */
	private function applyEvent(AtprotoEvent $event, ?DateTimeImmutable $notBefore): array
	{
		if ($event->kind === AtprotoEventKind::Account) {
			return $this->applyAccount($event);
		}

		return $this->applyRecord($event, $notBefore);
	}

	/**
	 * @return array{applied: int, skipped: int, conflicted: int, deleted: int}
	 */
	private function applyAccount(AtprotoEvent $event): array
	{
		$status = $event->accountStatus
			?? ($event->active === true ? AtprotoAccountStatus::Active : AtprotoAccountStatus::Deleted);

		if (!$status->isAvailable() && !$this->authoritative()) {
			// An unverified takedown hint must not deactivate the account or
			// purge its records; the claim waits for an authoritative re-check.
			$this->defer(AtprotoPendingEvent::forAccount(
				$event->source,
				$event->did,
				Time::toSecondPrecision($event->receivedAt),
			));

			return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
		}

		$existingAccount = $this->store->account($event->source, $event->did);
		$handle = $event->handle ?? $existingAccount?->handle;

		if ($handle !== null) {
			$existingHandle = $this->store->accountByHandle($event->source, $handle);
			if ($existingHandle !== null && $existingHandle->did !== $event->did) {
				// One conflicting identity event must not poison the page:
				// count it conflicted and let the checkpoint advance, or
				// sync stalls on this event forever.
				return ['applied' => 0, 'skipped' => 0, 'conflicted' => 1, 'deleted' => 0];
			}
		}

		$this->store->saveAccount(new AtprotoRemoteAccount(
			$event->source,
			$event->did,
			$handle,
			$status,
			$status->isAvailable(),
			Time::toSecondPrecision($event->receivedAt),
		));

		$deleted = $status->isAvailable() ? 0 : $this->store->deleteRecords($event->source, $event->did);

		return ['applied' => 1, 'skipped' => 0, 'conflicted' => 0, 'deleted' => $deleted];
	}

	/**
	 * @return array{applied: int, skipped: int, conflicted: int, deleted: int}
	 */
	private function applyRecord(AtprotoEvent $event, ?DateTimeImmutable $notBefore): array
	{
		$uri = $event->uri();
		if ($uri === null) {
			return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
		}

		$existing = $this->store->record($event->source, $uri);
		$ordering = $this->compare($existing, $event);
		if ($ordering === 'older') {
			return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
		}

		if ($ordering === 'conflict') {
			return ['applied' => 0, 'skipped' => 0, 'conflicted' => 1, 'deleted' => 0];
		}

		if ($ordering === 'duplicate') {
			return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
		}

		$account = $this->store->account($event->source, $event->did);
		if ($account !== null && !$account->active) {
			return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
		}

		foreach ($this->gatingLabels($event) as $label) {
			if (!$this->allowsLabel($label)) {
				if ($existing !== null && !$existing->deleted) {
					if (!$this->authoritative()) {
						$this->defer(AtprotoPendingEvent::forRecord(
							$event->source,
							$event->did,
							(string) $event->collection,
							(string) $event->rkey,
							$event->cid ?? $existing->cid,
							Time::toSecondPrecision($event->receivedAt),
						));

						return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
					}

					$this->store->saveRecord(new AtprotoRemoteRecord(
						$event->source,
						$event->did,
						(string) $event->collection,
						(string) $event->rkey,
						$uri,
						$event->cid ?? $existing->cid,
						$event->rev,
						$event->sequence,
						[],
						true,
						null,
						Time::toSecondPrecision($event->receivedAt),
						Time::toSecondPrecision($this->clock->now()),
					));

					return ['applied' => 1, 'skipped' => 0, 'conflicted' => 0, 'deleted' => 1];
				}

				return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
			}
		}

		if ($event->operation === AtprotoRecordOperation::Delete) {
			if ($existing?->deleted === true) {
				return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
			}

			if (!$this->authoritative()) {
				// A relay hint cannot tombstone a record by itself; the claim
				// is queued until an authoritative source confirms the delete.
				$this->defer(AtprotoPendingEvent::forRecord(
					$event->source,
					$event->did,
					(string) $event->collection,
					(string) $event->rkey,
					$event->cid ?? $existing?->cid,
					Time::toSecondPrecision($event->receivedAt),
				));

				return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
			}

			$this->store->saveRecord(new AtprotoRemoteRecord(
				$event->source,
				$event->did,
				(string) $event->collection,
				(string) $event->rkey,
				$uri,
				$event->cid ?? $existing?->cid,
				$event->rev,
				$event->sequence,
				[],
				true,
				null,
				Time::toSecondPrecision($event->receivedAt),
				Time::toSecondPrecision($this->clock->now()),
			));

			return [
				'applied' => 1,
				'skipped' => 0,
				'conflicted' => 0,
				'deleted' => $existing === null ? 0 : 1,
			];
		}

		$candidate = new AtprotoRemoteRecord(
			$event->source,
			$event->did,
			(string) $event->collection,
			(string) $event->rkey,
			$uri,
			$event->cid,
			$event->rev,
			$event->sequence,
			$event->record,
			false,
			null,
			Time::toSecondPrecision($event->receivedAt),
			Time::toSecondPrecision($this->clock->now()),
			$event->labels,
		);

		$publishedAt = null;
		if ($candidate->isPost()) {
			$projection = AtprotoPostProjection::fromRecord($candidate, $this->blobs);
			if ($projection === null) {
				return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
			}

			$publishedAt = $projection->createdAt;
		}

		if ($notBefore !== null && $publishedAt !== null && $publishedAt < $notBefore) {
			return ['applied' => 0, 'skipped' => 1, 'conflicted' => 0, 'deleted' => 0];
		}

		$this->store->saveRecord(new AtprotoRemoteRecord(
			$candidate->source,
			$candidate->did,
			$candidate->collection,
			$candidate->rkey,
			$candidate->uri,
			$candidate->cid,
			$candidate->rev,
			$candidate->sequence,
			$candidate->record,
			false,
			$publishedAt,
			$candidate->receivedAt,
			$candidate->updatedAt,
			$candidate->labels,
		));

		return ['applied' => 1, 'skipped' => 0, 'conflicted' => 0, 'deleted' => 0];
	}

	private function allowsLabel(AtprotoLabel $label): bool
	{
		return $this->moderation->allowsLabel($label);
	}

	/**
	 * The viewer's resolved label policy, or `null` when no viewer context
	 * exists: no viewer named, no labeler service wired, or the viewer has no
	 * linked AT identity. A `null` policy fails closed for labelled records.
	 */
	private function viewerLabelPolicy(?string $viewerUserId, ?string $viewerAccountDid): ?AtprotoViewerLabelPolicy
	{
		if ($viewerUserId === null || trim($viewerUserId) === '' || $this->labelers === null) {
			return null;
		}

		try {
			return $this->labelers->viewerPolicy($viewerUserId, $viewerAccountDid);
		} catch (AtprotoAccountNotConnectedException) {
			return null;
		}
	}

	/**
	 * Judges one stored record's retained labels for a read.
	 *
	 * @param list<AtprotoLabel> $labels
	 *
	 * @return AtprotoLabelVerdict|false|null the verdict to attach, `false`
	 *         when the record must be hidden, `null` when there is nothing to judge
	 */
	private function labelVerdict(
		array $labels,
		string $subjectUri,
		string $authorDid,
		?AtprotoViewerLabelPolicy $policy,
	): AtprotoLabelVerdict|false|null {
		if ($labels === []) {
			return null;
		}

		// The host policy is re-checked at read so a labeler blocked after the
		// record was stored cannot resurface through the cache.
		foreach ($labels as $label) {
			if (!$this->allowsLabel($label)) {
				return false;
			}
		}

		if ($policy === null) {
			// No viewer context: the verdict cannot be computed, so the
			// labelled record fails closed rather than being served unjudged.
			return false;
		}

		$verdict = $policy->verdict($labels, $subjectUri, $authorDid);

		return $verdict->action === AtprotoLabelAction::Hide ? false : $verdict;
	}

	/**
	 * Whether the source's claims may drive destructive changes. A source
	 * that does not declare its provenance is treated as an unverified
	 * relay hint: fail closed.
	 */
	private function authoritative(): bool
	{
		return $this->source instanceof AtprotoProvenanceAware
			&& $this->source->provenance()->authoritative();
	}

	/**
	 * Queues a destructive hint for authoritative re-check. Without a wired
	 * queue the claim is dropped — still fail closed, never applied.
	 */
	private function defer(AtprotoPendingEvent $event): void
	{
		$this->pendingEvents?->enqueue($event);
	}

	private function confirm(AtprotoPendingEvent $event): bool
	{
		$verifier = $this->verifier;
		if ($verifier === null) {
			return false;
		}

		if ($event->kind === AtprotoPendingKind::RecordDelete) {
			return $verifier->confirmsRecordDelete(
				$event->source,
				$event->did,
				(string) $event->collection,
				(string) $event->rkey,
				$event->cid,
			);
		}

		return $verifier->confirmsAccountUnavailable($event->source, $event->did);
	}

	/**
	 * Applies one confirmed claim. Record deletes become tombstones ordered
	 * against the stored row; account takedowns deactivate the account and
	 * purge its records, matching the verified-event path.
	 */
	private function applyConfirmed(AtprotoPendingEvent $event): void
	{
		if ($event->kind === AtprotoPendingKind::AccountUnavailable) {
			$existing = $this->store->account($event->source, $event->did);
			$this->store->saveAccount(new AtprotoRemoteAccount(
				$event->source,
				$event->did,
				$existing?->handle,
				AtprotoAccountStatus::Deleted,
				false,
				Time::toSecondPrecision($event->receivedAt),
			));
			$this->store->deleteRecords($event->source, $event->did);

			return;
		}

		$uri = $event->uri;
		if ($uri === null) {
			return;
		}

		$existing = $this->store->record($event->source, $uri);
		if ($existing === null || $existing->deleted) {
			return;
		}

		$this->store->saveRecord(new AtprotoRemoteRecord(
			$event->source,
			$event->did,
			(string) $event->collection,
			(string) $event->rkey,
			$uri,
			$event->cid ?? $existing->cid,
			$existing->rev,
			$existing->sequence,
			[],
			true,
			null,
			Time::toSecondPrecision($event->receivedAt),
			Time::toSecondPrecision($this->clock->now()),
		));
	}

	/**
	 * The labels that may gate this event at ingest: in-scope for the record
	 * or its author and unexpired. Negations are included on purpose — a
	 * blocked labeler must not bypass the host policy by sending only a
	 * negation. Negation resolution happens later, in the viewer policy,
	 * where it decides which labels actually apply to a projection.
	 *
	 * @return list<AtprotoLabel>
	 */
	private function gatingLabels(AtprotoEvent $event): array
	{
		$uri = $event->uri();
		$now = Time::toSecondPrecision($this->clock->now());

		$effective = [];
		foreach ($event->labels as $label) {
			if ($label->isExpired($now)
				|| ($uri !== null && !$label->appliesTo($uri, $event->did))
			) {
				continue;
			}

			$effective[] = $label;
		}

		return $effective;
	}

	/**
	 * @return string `newer`, `older`, `duplicate` or `conflict`
	 */
	private function compare(?AtprotoRemoteRecord $existing, AtprotoEvent $event): string
	{
		if ($existing === null) {
			return 'newer';
		}

		if ($existing->sequence !== null && $event->sequence !== null) {
			if ($event->sequence < $existing->sequence) {
				return 'older';
			}

			if ($event->sequence === $existing->sequence) {
				return $this->sameVersion($existing, $event) ? 'duplicate' : 'conflict';
			}

			return 'newer';
		}

		if ($existing->rev !== null && $event->rev !== null) {
			$comparison = strcmp($event->rev, $existing->rev);
			if ($comparison < 0) {
				return 'older';
			}

			if ($comparison === 0) {
				return $this->sameVersion($existing, $event) ? 'duplicate' : 'conflict';
			}
		}

		return 'newer';
	}

	private function sameVersion(AtprotoRemoteRecord $existing, AtprotoEvent $event): bool
	{
		if ($event->operation === AtprotoRecordOperation::Delete && $existing->deleted) {
			return true;
		}

		return $existing->cid !== null && $event->cid !== null && $existing->cid === $event->cid;
	}

	private function statusFor(?AtprotoSyncCheckpoint $checkpoint): AtprotoSourceStatus
	{
		if ($checkpoint === null) {
			return AtprotoSourceStatus::live($this->source->name(), null);
		}

		if ($checkpoint->stale) {
			return AtprotoSourceStatus::stale(
				$checkpoint->source,
				$checkpoint->lastAttemptAt,
				$checkpoint->lastError,
			);
		}

		return AtprotoSourceStatus::live($checkpoint->source, $checkpoint->lastAttemptAt);
	}

	private function markFailed(AtprotoSyncCheckpoint $checkpoint, Throwable $exception): void
	{
		try {
			$this->store->saveCheckpoint($checkpoint->failed(
				Time::toSecondPrecision($this->clock->now()),
				$exception->getMessage(),
			));
		} catch (Throwable) {
			// The source failure is the useful error; a failed status write
			// must not hide it. The next successful transaction overwrites it.
		}
	}

	private function transactional(callable $work): mixed
	{
		return $this->transactions === null ? $work() : $this->transactions->transaction($work);
	}

	private function limit(int $limit): int
	{
		return max(1, min(self::MAX_LIMIT, $limit));
	}

	private function encodeCursor(AtprotoRemoteRecord $record): string
	{
		if ($record->publishedAt === null) {
			throw new \LogicException('A timeline cursor needs a published record.');
		}

		$raw = Time::format($record->publishedAt) . '|' . $record->uri;

		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}

	/**
	 * @return array{0: DateTimeImmutable, 1: string}
	 */
	private function decodeCursor(string $cursor): array
	{
		$padding = strlen($cursor) % 4;
		$decoded = base64_decode(strtr($cursor, '-_', '+/') . ($padding === 0 ? '' : str_repeat('=', 4 - $padding)), true);
		if ($decoded === false) {
			throw new AtprotoSyncException(AtprotoSyncException::INVALID_CURSOR, 'The feed cursor is not valid.');
		}

		$parts = explode('|', $decoded, 2);
		if (count($parts) !== 2 || !AtprotoIdentifiers::isAtUri($parts[1])) {
			throw new AtprotoSyncException(AtprotoSyncException::INVALID_CURSOR, 'The feed cursor is not valid.');
		}

		try {
			return [Time::parse($parts[0]), $parts[1]];
		} catch (\InvalidArgumentException) {
			throw new AtprotoSyncException(AtprotoSyncException::INVALID_CURSOR, 'The feed cursor is not valid.');
		}
	}
}
