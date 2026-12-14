<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCursor;
use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\RemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\MonotonicClock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityStreams;
use InvalidArgumentException;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;

/**
 * Bounded backfill of one remote actor's public outbox.
 *
 * Backfill is an explicit host operation, not part of the inbox. It is allowed
 * only for an actor that at least one local account follows, follows only the
 * outbox's own origin (so a remote document cannot redirect the fetch to an
 * arbitrary host) and never claims activity ids: a post already delivered is
 * found through the remote-post primary key and counted as a duplicate.
 *
 * It imports Create and Announce only. Deletes, threads and replies are
 * outside this slice; an optional RemoteMediaService catches up attachments
 * through the same bounded importer the inbox uses. The docs say so rather
 * than implying a complete mirror.
 *
 * Collection pages and entries follow the ActivityStreams shapes peers
 * actually emit: `first`/`next` may be a URL string, a Link, a reference
 * object or an embedded page, and relative links resolve against the
 * document's own `id`. `orderedItems` entries may be embedded activities or
 * URI-only references; a reference is fetched under a per-page budget, must
 * answer with the exact id that was requested, and a failed reference is
 * isolated to its entry. A `Create` whose `object` is a URI reference is
 * resolved the same way before the shared factory rules run.
 *
 * Every fetch goes through {@see RemoteFetcher} over a
 * {@see BoundedHttpClient}: the destination is validated (public addresses
 * only) and pinned before connecting, and the body is capped while reading.
 * The constructor therefore requires the bounded client and a host resolver;
 * a host that cannot provide both gets no backfill instead of an unbounded,
 * unchecked fetch against a peer-supplied outbox URL. Redirects are not
 * followed, preserving the same-origin rule for pagination.
 */
final class RemoteOutboxBackfill
{
	private const ACCEPT = 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"';

	/**
	 * Reference fetches one collection page may spend per batch. Matches the
	 * reference implementation's six requests per background page; the budget
	 * resets for every page a batch visits.
	 */
	private const DEFAULT_REFERENCES_PER_PAGE = 6;

	/** Reference fetches are cheap lookups, not page reads. */
	private const REFERENCE_TIMEOUT_SECONDS = 3;

	/** Page fetches keep the HTTP client's previous default timeout. */
	private const PAGE_TIMEOUT_SECONDS = 10;

	/**
	 * A collection page can carry embedded activities, so it gets more room
	 * than a single actor document; the cap still bounds memory while the
	 * peer-controlled body streams in.
	 */
	private const MAX_PAGE_BYTES = 5_242_880;

	/** One referenced activity or object, like one actor document. */
	private const MAX_REFERENCE_BYTES = 1_048_576;

	/**
	 * Fields that mark an `orderedItems` entry or a `Create`/`Update` object
	 * as embedded content rather than a bare reference. A reference carries
	 * only identity and link keys (`id`, `@id`, `href`, `type`); anything
	 * content-bearing stays on the embedded path the factory validates.
	 */
	private const CONTENT_KEYS = [
		'content', 'name', 'summary', 'attributedTo', 'mediaType', 'url', 'icon',
		'image', 'attachments', 'attachment', 'tag', 'emoji', 'duration',
		'startTime', 'endTime', 'location', 'inReplyTo', 'quote', 'updated',
		'eventStatus', 'externalParticipationUrl',
	];

	/** Envelope and collection keys that also mark an entry as embedded. */
	private const ENTRY_KEYS = [
		'object', 'first', 'next', 'orderedItems', 'items', 'partOf',
		'totalItems', 'current', 'prev', 'last',
	];

	/** The actor whose followers collection the memo below belongs to. */
	private ?string $followersActor = null;

	/** The verified followers collection URL for {@see $followersActor}. */
	private ?string $followersUrl = null;

	private readonly RemoteFetcher $documents;

	public function __construct(
		BoundedHttpClient $http,
		HostResolver $resolver,
		private readonly RemotePostRepository $remotePosts,
		private readonly RemotePostFactory $posts,
		private readonly FollowingRepository $following,
		private readonly ?BlockedActorPolicy $blockedActors = null,
		private readonly ?RemoteMediaService $remoteMedia = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?RemoteObjectTombstoneStore $tombstones = null,
		private readonly ?Clock $clock = null,
		private readonly ?RemoteActorFetcher $actors = null,
		private readonly ?BoostChainResolver $boostChains = null,
		private readonly int $referencesPerPage = self::DEFAULT_REFERENCES_PER_PAGE,
		?MonotonicClock $monotonicClock = null,
	) {
		if ($referencesPerPage < 1) {
			throw new InvalidArgumentException('The per-page reference budget must be at least one.');
		}

		$this->documents = $monotonicClock !== null
			? new RemoteFetcher($http, $resolver, $monotonicClock)
			: new RemoteFetcher($http, $resolver);
	}

	/**
	 * Runs the bounded walk to completion within the given totals.
	 *
	 * The synchronous form is the same walk as the queued one: each iteration
	 * is one checkpoint-style batch, so URI-only entries share the per-page
	 * reference budget and an entry deferred by an exhausted budget is resumed
	 * by the next iteration instead of being dropped when the item or page
	 * budget ends the run first.
	 *
	 * @throws RemoteBackfillException when the actor is not followed or a page cannot be used
	 */
	public function backfill(
		string $actorId,
		string $outboxUrl,
		int $maxPages = 10,
		int $maxItems = 200,
	): BackfillReport {
		if ($maxPages < 1 || $maxItems < 1) {
			throw new InvalidArgumentException('Backfill limits must be at least one.');
		}

		$cursor = null;
		$pages = 0;
		$items = 0;
		$stored = 0;
		$duplicates = 0;
		$skipped = 0;

		while (true) {
			$remainingItems = $maxItems - $items;
			$remainingPages = $maxPages - $pages;
			if ($remainingItems < 1 || $remainingPages < 1) {
				break;
			}

			$step = $this->backfillStep(
				$actorId,
				$outboxUrl,
				$cursor,
				$remainingItems,
				$remainingPages,
			);

			$pages += $step->pages;
			$items += $step->items;
			$stored += $step->stored;
			$duplicates += $step->duplicates;
			$skipped += $step->skipped;
			$cursor = $step->cursor;

			if ($step->done) {
				break;
			}
		}

		return new BackfillReport($pages, $items, $stored, $duplicates, $skipped);
	}

	/**
	 * Runs one bounded batch of a resumable backfill.
	 *
	 * The guards, pagination scope and import rules are the same as
	 * {@see self::backfill()}, but the walk state lives in the cursor: the
	 * caller persists it and hands it back on the next batch, so a queued job
	 * survives restarts. A null cursor starts at the outbox root; a stored
	 * cursor resumes at its page and item offset. Replayed items are safe —
	 * post storage deduplicates on the activity id.
	 *
	 * URI-only entries and `Create.object` references are resolved through
	 * {@see self::fetchReference()}: same-origin, exact-id, budgeted per page
	 * and isolated per entry. When the budget cannot cover the next reference
	 * the batch stops *before* that entry and the cursor keeps its offset, so
	 * the unfinished entry is preserved rather than dropped.
	 *
	 * @throws RemoteBackfillException on the same refusals as backfill()
	 */
	public function backfillStep(
		string $actorId,
		string $outboxUrl,
		?RemoteBackfillCursor $cursor,
		int $maxItems,
		int $maxPages,
	): RemoteBackfillStep {
		if ($maxPages < 1 || $maxItems < 1) {
			throw new InvalidArgumentException('Backfill limits must be at least one.');
		}

		if ($this->blockedActors?->isBlocked($actorId) === true) {
			throw new RemoteBackfillException(
				'blocked_actor',
				'The actor is blocked by the host policy.',
			);
		}

		if ($this->following->localUserIdsForActor($actorId) === []) {
			throw new RemoteBackfillException(
				'not_followed',
				'Only an actor followed by a local account can be backfilled.',
			);
		}

		$outboxUrl = $this->absoluteUrl($outboxUrl);

		$pages = 0;
		$items = 0;
		$stored = 0;
		$duplicates = 0;
		$skipped = 0;

		$position = $cursor;
		$pending = null;

		while (true) {
			if ($pending !== null) {
				// An embedded `next` page already in hand: no fetch was needed,
				// but it still spends one page of the batch budget.
				$page = $pending['page'];
				$pageCursor = $pending['cursor'];
				$base = $pending['base'];
				$pending = null;
				$index = 0;
			} else {
				[$page, $pageCursor, $fetches, $base] = $this->stepPage($outboxUrl, $position);
				$pages += $fetches;
				$index = $position?->itemOffset ?? 0;
			}

			$orderedItems = $page['orderedItems'] ?? [];
			if (!is_array($orderedItems)) {
				throw new RemoteBackfillException(
					'invalid_document',
					'An outbox page needs an orderedItems array.',
				);
			}

			$total = count($orderedItems);
			$consumed = 0;
			$references = $this->referencesPerPage;

			for (; $index < $total && $consumed < $maxItems; $index++) {
				$item = $orderedItems[$index];
				if (!is_string($item) && !is_array($item)) {
					$consumed++;
					$items++;
					$skipped++;
					continue;
				}

				$resolved = $this->resolveEntry($item, $base, $outboxUrl, $references);
				if ($resolved['status'] === 'deferred') {
					// The reference budget ran out before this entry could be
					// resolved; the cursor keeps it so the next batch resumes
					// exactly here instead of dropping or storing it blind.
					return new RemoteBackfillStep(
						new RemoteBackfillCursor($pageCursor->pageUrl, $pageCursor->embedded, $index),
						false,
						$pages,
						$items,
						$stored,
						$duplicates,
						$skipped,
					);
				}

				$consumed++;
				$items++;

				if ($resolved['status'] === 'skipped') {
					$skipped++;
					continue;
				}

				$activityActor = $this->activityActor($resolved['document']);
				if ($activityActor !== null && $activityActor !== $actorId) {
					$skipped++;
					continue;
				}

				$outcome = $this->importActivity($actorId, $resolved['document']);
				if ($outcome === 'stored') {
					$stored++;
				} elseif ($outcome === 'duplicate') {
					$duplicates++;
				} else {
					$skipped++;
				}
			}

			if ($index < $total) {
				// The item budget ran out inside this page; the next batch
				// resumes at the first unprocessed entry.
				return new RemoteBackfillStep(
					new RemoteBackfillCursor($pageCursor->pageUrl, $pageCursor->embedded, $index),
					false,
					$pages,
					$items,
					$stored,
					$duplicates,
					$skipped,
				);
			}

			$link = $this->collectionLink($page['next'] ?? null, $base, $outboxUrl);
			if ($link === null) {
				return new RemoteBackfillStep(
					$pageCursor,
					true,
					$pages,
					$items,
					$stored,
					$duplicates,
					$skipped,
				);
			}

			if ($link['embedded'] !== null) {
				// An embedded `next` page resumes through its own `id`: the
				// cursor stores that URL so a later batch can fetch it again.
				if ($link['id'] === null) {
					throw new RemoteBackfillException(
						'invalid_document',
						'An embedded collection page needs an id to resume from.',
					);
				}

				$embeddedUrl = $this->pageUrl($link['id'], $base, $outboxUrl);
				$embeddedCursor = new RemoteBackfillCursor($embeddedUrl, false, 0);
				if ($pages >= $maxPages) {
					return new RemoteBackfillStep(
						$embeddedCursor,
						false,
						$pages,
						$items,
						$stored,
						$duplicates,
						$skipped,
					);
				}

				$pages++;
				$pending = [
					'page' => $link['embedded'],
					'cursor' => $embeddedCursor,
					'base' => $this->documentBase($link['embedded'], $embeddedUrl),
				];
				continue;
			}

			$nextCursor = new RemoteBackfillCursor($link['url'], false, 0);
			if ($pages >= $maxPages) {
				return new RemoteBackfillStep(
					$nextCursor,
					false,
					$pages,
					$items,
					$stored,
					$duplicates,
					$skipped,
				);
			}

			$position = $nextCursor;
		}
	}

	/**
	 * Fetches the page a step batch works on.
	 *
	 * A null position reads the outbox root and applies the same `first`
	 * resolution as {@see self::backfill()}: an `OrderedCollection` without
	 * items defers to its first page, which may be a URL, a Link, a reference
	 * or an embedded page. A stored position fetches exactly its URL;
	 * `embedded` selects the document's `first` member so an embedded page can
	 * be resumed by fetching the outbox again.
	 *
	 * The returned base URL resolves relative links inside the page: the
	 * document's own `id` when it is an absolute http(s) URL, else the URL the
	 * page was fetched from.
	 *
	 * @return array{0: array<string, mixed>, 1: RemoteBackfillCursor, 2: int, 3: string}
	 */
	private function stepPage(string $outboxUrl, ?RemoteBackfillCursor $position): array
	{
		if ($position !== null) {
			$document = $this->fetchPage($position->pageUrl);
			$page = $position->embedded ? ($document['first'] ?? null) : $document;
			if (!is_array($page)) {
				throw new RemoteBackfillException(
					'invalid_document',
					'The outbox first page must be a URL or an embedded page.',
				);
			}

			return [$page, $position, 1, $this->documentBase($page, $position->pageUrl)];
		}

		return $this->startPage($outboxUrl);
	}

	/**
	 * Reads the outbox root and resolves its `first` member.
	 *
	 * @return array{0: array<string, mixed>, 1: RemoteBackfillCursor, 2: int, 3: string}
	 */
	private function startPage(string $outboxUrl): array
	{
		$document = $this->fetchPage($outboxUrl);
		$base = $this->documentBase($document, $outboxUrl);
		$first = $document['first'] ?? null;

		if (isset($document['orderedItems']) || $first === null) {
			return [$document, new RemoteBackfillCursor($outboxUrl, false, 0), 1, $base];
		}

		$link = $this->collectionLink($first, $base, $outboxUrl);
		if ($link === null) {
			throw new RemoteBackfillException(
				'invalid_document',
				'The outbox first page must be a URL or an embedded page.',
			);
		}

		if ($link['embedded'] !== null) {
			return [
				$link['embedded'],
				new RemoteBackfillCursor($outboxUrl, true, 0),
				1,
				$this->documentBase($link['embedded'], $outboxUrl),
			];
		}

		$page = $this->fetchPage($link['url']);

		return [$page, new RemoteBackfillCursor($link['url'], false, 0), 2, $this->documentBase($page, $link['url'])];
	}

	/**
	 * Normalizes one `orderedItems` entry into an activity document.
	 *
	 * Embedded entries pass through untouched (a `Create` whose `object` is a
	 * URI reference gets it resolved first). URI-only entries — strings,
	 * Links, bare references — are fetched through {@see self::fetchReference()}.
	 * `deferred` means the per-page budget ran out before the entry could be
	 * resolved and the caller must keep the entry in its cursor; `skipped`
	 * means the entry was examined and needs no further work.
	 *
	 * @return array{status: 'ready'|'deferred'|'skipped', document: ?array<string, mixed>}
	 */
	private function resolveEntry(mixed $item, string $base, string $scope, int &$references): array
	{
		$uri = null;
		$document = null;

		if (is_string($item)) {
			$candidate = trim($item);
			if ($candidate === '') {
				return ['status' => 'skipped', 'document' => null];
			}
			$uri = $candidate;
		} elseif (is_array($item)) {
			if ($this->entryIsReference($item)) {
				$uri = $this->uriReference($item);
			} else {
				$document = $item;
			}
		} else {
			return ['status' => 'skipped', 'document' => null];
		}

		if ($document === null) {
			if ($uri === null) {
				return ['status' => 'skipped', 'document' => null];
			}

			if ($references < 1) {
				return ['status' => 'deferred', 'document' => null];
			}
			$references--;

			$document = $this->fetchReference($uri, $base, $scope);
			if ($document === null) {
				return ['status' => 'skipped', 'document' => null];
			}
		}

		// A Create may reference its object by URI instead of embedding it;
		// the reference goes through the same origin and identity checks.
		if (ActivityStreams::activityType($document['type'] ?? null) === 'Create') {
			$objectUri = $this->objectReferenceUri($document['object'] ?? null);
			if ($objectUri !== null) {
				// An entry needs at most two fetches: the activity itself and
				// its object. When the budget can never hold both, the entry is
				// skipped rather than deferred forever.
				$needed = $uri === null ? 1 : 2;
				if ($references < 1) {
					return [
						'status' => $needed <= $this->referencesPerPage ? 'deferred' : 'skipped',
						'document' => null,
					];
				}
				$references--;

				$object = $this->fetchReference($objectUri, $base, $scope);
				if ($object === null) {
					return ['status' => 'skipped', 'document' => null];
				}

				$document['object'] = $object;
			}
		}

		return ['status' => 'ready', 'document' => $document];
	}

	/**
	 * Fetches one referenced activity or object.
	 *
	 * References obey the same origin rule as pagination and must answer with
	 * the exact id that was requested, so a peer cannot substitute a different
	 * document for the URI the outbox listed. Every failure — transport,
	 * status, JSON or identity — is isolated to the entry and reported as
	 * null; it never aborts the page.
	 *
	 * @return array<string, mixed>|null
	 */
	private function fetchReference(string $uri, string $base, string $scope): ?array
	{
		$absolute = $this->absolutize($uri, $base);
		if ($absolute === null) {
			return null;
		}

		try {
			$absolute = $this->absoluteUrl($absolute);
			$this->sameOrigin($scope, $absolute);
		} catch (RemoteBackfillException) {
			return null;
		}

		try {
			$result = $this->documents->fetch(
				$absolute,
				self::ACCEPT,
				self::REFERENCE_TIMEOUT_SECONDS,
				self::MAX_REFERENCE_BYTES,
				0,
			);
		} catch (RemoteFetchException) {
			return null;
		}

		try {
			$document = json_decode($result->body, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}

		if (!is_array($document)) {
			return null;
		}

		$id = $document['id'] ?? null;
		if (!is_string($id) || trim($id) !== $absolute) {
			return null;
		}

		return $document;
	}

	/**
	 * Resolves a `first`/`next` member to a page link.
	 *
	 * Returns null when the member is absent or a scalar that names nothing;
	 * `embedded` carries an inline page (which resumes through its own `id`),
	 * `url` an absolute same-origin page URL.
	 *
	 * @return array{embedded: ?array<string, mixed>, id: ?string, url: ?string}|null
	 */
	private function collectionLink(mixed $value, string $base, string $scope): ?array
	{
		if ($value === null) {
			return null;
		}

		if (is_array($value) && is_array($value['orderedItems'] ?? null)) {
			return ['embedded' => $value, 'id' => $this->uriReference($value), 'url' => null];
		}

		$target = $this->uriReference($value);
		if ($target === null) {
			if (is_array($value)) {
				throw new RemoteBackfillException(
					'invalid_document',
					'A collection link must be a URL, a Link or a reference.',
				);
			}

			return null;
		}

		return ['embedded' => null, 'id' => null, 'url' => $this->pageUrl($target, $base, $scope)];
	}

	/**
	 * Validates a collection page URL: absolute http(s), no credentials and
	 * the same origin as the outbox.
	 */
	private function pageUrl(string $target, string $base, string $scope): string
	{
		$absolute = $this->absolutize($target, $base);
		if ($absolute === null) {
			throw new RemoteBackfillException(
				'invalid_document',
				'A collection link must resolve to a plain http(s) URL.',
			);
		}

		try {
			$absolute = $this->absoluteUrl($absolute);
			$this->sameOrigin($scope, $absolute);
		} catch (RemoteBackfillException $exception) {
			if ($exception->reason === 'invalid_outbox') {
				throw new RemoteBackfillException(
					'invalid_document',
					'A collection link must resolve to a plain http(s) URL.',
				);
			}

			throw $exception;
		}

		return $absolute;
	}

	/**
	 * The base URL relative links inside a document resolve against: the
	 * document's own `id` when it is an absolute http(s) URL, else the URL the
	 * document was read from.
	 *
	 * @param array<string, mixed> $document
	 */
	private function documentBase(array $document, string $fallback): string
	{
		$id = $document['id'] ?? null;
		if (is_string($id) && trim($id) !== '') {
			try {
				return $this->absoluteUrl(trim($id));
			} catch (RemoteBackfillException) {
				// Fall through to the fetch URL.
			}
		}

		return $fallback;
	}

	/**
	 * Whether an `orderedItems` entry is a bare reference rather than an
	 * embedded activity or object. Embedded content always carries at least
	 * one content, envelope or collection key; a reference carries only
	 * identity and link keys.
	 *
	 * @param array<string, mixed> $item
	 */
	private function entryIsReference(array $item): bool
	{
		foreach ([...self::CONTENT_KEYS, ...self::ENTRY_KEYS] as $key) {
			if (array_key_exists($key, $item)) {
				return false;
			}
		}

		return $this->uriReference($item) !== null;
	}

	/**
	 * The URI a `Create.object` reference names, or null when the object is
	 * embedded content (or not a reference at all).
	 */
	private function objectReferenceUri(mixed $object): ?string
	{
		if (is_string($object)) {
			$object = trim($object);

			return $object === '' ? null : $object;
		}

		if (!is_array($object)) {
			return null;
		}

		foreach (self::CONTENT_KEYS as $key) {
			if (array_key_exists($key, $object)) {
				return null;
			}
		}

		return $this->uriReference($object);
	}

	/**
	 * The URI an ActivityStreams value references: a string is itself, a Link
	 * points at its `href`, a bare reference at its `id` (or `@id`).
	 */
	private function uriReference(mixed $value): ?string
	{
		if (is_string($value)) {
			$value = trim($value);

			return $value === '' ? null : $value;
		}

		if (!is_array($value)) {
			return null;
		}

		$keys = ($value['type'] ?? null) === 'Link' ? ['href', 'id', '@id'] : ['id', '@id', 'href'];
		foreach ($keys as $key) {
			$candidate = $value[$key] ?? null;
			if (is_string($candidate) && trim($candidate) !== '') {
				return trim($candidate);
			}
		}

		return null;
	}

	/**
	 * Resolves a possibly-relative URI against the document it appeared in.
	 *
	 * @return string|null the absolute URI, or null when it cannot be formed
	 */
	private function absolutize(string $reference, string $base): ?string
	{
		$reference = trim($reference);
		if ($reference === '' || preg_match('/[\x00-\x20\x7f]/', $reference) === 1) {
			return null;
		}

		if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $reference) === 1) {
			return $reference;
		}

		$baseParts = parse_url($base);
		if (!is_array($baseParts) || !isset($baseParts['scheme'], $baseParts['host'])) {
			return null;
		}

		$scheme = strtolower((string) $baseParts['scheme']);
		$authority = $scheme . '://' . $baseParts['host']
			. (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');

		if (str_starts_with($reference, '//')) {
			return $scheme . ':' . $reference;
		}

		// Split off the fragment and query before merging the path.
		$fragment = '';
		$hash = strpos($reference, '#');
		if ($hash !== false) {
			$fragment = substr($reference, $hash);
			$reference = substr($reference, 0, $hash);
		}
		$query = '';
		$question = strpos($reference, '?');
		if ($question !== false) {
			$query = substr($reference, $question);
			$reference = substr($reference, 0, $question);
		}

		if ($reference === '') {
			// A bare '?query' or '#fragment' keeps the base document's path.
			return $authority . $this->removeDotSegments((string) ($baseParts['path'] ?? '/')) . $query . $fragment;
		}

		if (str_starts_with($reference, '/')) {
			$path = $reference;
		} else {
			// Merge: the base's last segment is replaced by the reference.
			$merged = (string) preg_replace('#/[^/]*$#', '/', (string) ($baseParts['path'] ?? '')) . $reference;
			if (!str_starts_with($merged, '/')) {
				$merged = '/' . $merged;
			}
			$path = $merged;
		}

		return $authority . $this->removeDotSegments($path) . $query . $fragment;
	}

	/**
	 * RFC 3986 dot-segment removal for merged relative paths.
	 */
	private function removeDotSegments(string $path): string
	{
		$output = '';
		while ($path !== '') {
			if (str_starts_with($path, '../')) {
				$path = substr($path, 3);
			} elseif (str_starts_with($path, './')) {
				$path = substr($path, 2);
			} elseif (str_starts_with($path, '/./')) {
				$path = '/' . substr($path, 3);
			} elseif ($path === '/.') {
				$path = '/';
			} elseif (str_starts_with($path, '/../')) {
				$path = '/' . substr($path, 4);
				$output = (string) preg_replace('#/[^/]*$#', '', $output);
			} elseif ($path === '/..') {
				$path = '/';
				$output = (string) preg_replace('#/[^/]*$#', '', $output);
			} elseif ($path === '.' || $path === '..') {
				$path = '';
			} else {
				// Move the first path segment, keeping its leading slash.
				$start = str_starts_with($path, '/') ? 1 : 0;
				$next = strpos($path, '/', $start);
				$segment = $next === false ? $path : substr($path, 0, $next);
				$output .= $segment;
				$path = substr($path, strlen($segment));
			}
		}

		return $output === '' ? '/' : $output;
	}

	/**
	 * The actor's advertised followers collection, resolved once per actor.
	 *
	 * The outbox walk only knows the actor id, so the verified collection
	 * URL comes from the actor document through the same guarded fetcher
	 * the rest of federation uses. An unavailable or collection-less
	 * document yields null: followers-addressed objects then fail closed
	 * while public ones still import.
	 */
	private function followersUrl(string $actorId): ?string
	{
		if ($this->followersActor === $actorId) {
			return $this->followersUrl;
		}

		$this->followersActor = $actorId;
		$this->followersUrl = null;
		try {
			$this->followersUrl = $this->actors?->fetch($actorId)->followersUrl;
		} catch (\Throwable) {
			// Unverified stays unverified; see the method docblock.
		}

		return $this->followersUrl;
	}

	/**
	 * @param array<string, mixed> $activity
	 *
	 * @return 'stored'|'duplicate'|'skipped'
	 */
	private function importActivity(string $actorId, array $activity): string
	{
		$type = ActivityStreams::activityType($activity['type'] ?? null);
		if ($type === null) {
			return 'skipped';
		}

		try {
			if ($type === 'Create') {
				$post = $this->posts->fromCreate($actorId, $activity, $this->followersUrl($actorId));
			} elseif ($type === 'Announce') {
				$announcedId = $this->posts->targetId($activity['object'] ?? null, 'Announce');
				$objectId = $this->boostChains?->resolve($announcedId) ?? $announcedId;
				if ($objectId !== $announcedId) {
					// Same canonical retarget as the inbox: a boost of a boost
					// counts toward the root object, not the chain hop.
					$activity['object'] = $objectId;
				}
				$target = $this->remotePosts->findPostByObjectId($objectId);
				$post = $this->posts->fromAnnounce($actorId, $activity, $target, $this->followersUrl($actorId));
			} else {
				return 'skipped';
			}
		} catch (InboxRejectedException | InvalidArgumentException) {
			return 'skipped';
		}

		// An outbox is a snapshot, not a delivery log: it still lists objects
		// the author deleted after publishing them. Owner-scoped tombstones
		// keep those from being stored again.
		if ($this->isTombstoned($post)) {
			return 'skipped';
		}

		try {
			$this->remotePosts->insert($post);
		} catch (DatabaseException $exception) {
			$existing = $this->remotePosts->findByActivityId($post->activityId);
			if ($existing !== null) {
				// A historical row may predate media ingestion or have failed
				// imports earlier. Re-run the idempotent importer so a later
				// backfill can repair it without creating a second post.
				if ($existing->deletedAt === null) {
					$this->importMedia($existing, $activity);
				}

				return 'duplicate';
			}

			throw $exception;
		}

		$this->importMedia($post, $activity);

		return 'stored';
	}

	/**
	 * Whether the post's own author tombstoned the object or the activity
	 * that carried it. A boost is checked against the announced author too:
	 * the announcer's tombstones cannot suppress somebody else's object, but
	 * the author's can.
	 */
	private function isTombstoned(RemotePost $post): bool
	{
		if ($this->tombstones === null) {
			return false;
		}

		$now = ($this->clock ?? new SystemClock())->now();
		$authors = [$post->actorId];
		if ($post->objectAuthorId !== null) {
			$authors[] = $post->objectAuthorId;
		}

		foreach ($authors as $author) {
			if ($this->tombstones->isDeleted($author, $post->objectId, $now)
				|| $this->tombstones->isDeleted($author, $post->activityId, $now)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Media is best-effort like the live inbox: a broken historical image must
	 * not discard the post or turn a stored activity into a skipped one.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function importMedia(RemotePost $post, array $activity): void
	{
		if ($this->remoteMedia === null) {
			return;
		}

		try {
			$this->remoteMedia->import($post, $activity['object'] ?? null);
		} catch (\Throwable $exception) {
			($this->logger ?? new NullLogger())->warning('Backfill media import failed.', [
				'activity_id' => $post->activityId,
				'reason' => 'remote_media_import_failed',
				'error' => $exception->getMessage(),
			]);
		}
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function activityActor(array $activity): ?string
	{
		$actor = $activity['actor'] ?? null;
		if (is_string($actor) && trim($actor) !== '') {
			return trim($actor);
		}

		if (is_array($actor)) {
			$id = $actor['id'] ?? null;
			if (is_string($id) && trim($id) !== '') {
				return trim($id);
			}
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function fetchPage(string $url): array
	{
		try {
			$result = $this->documents->fetch(
				$url,
				self::ACCEPT,
				self::PAGE_TIMEOUT_SECONDS,
				self::MAX_PAGE_BYTES,
				0,
			);
		} catch (RemoteFetchException) {
			throw new RemoteBackfillException('fetch_failed', 'The outbox could not be fetched.');
		}

		try {
			$document = json_decode($result->body, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new RemoteBackfillException('invalid_document', 'The outbox is not valid JSON.');
		}

		if (!is_array($document)) {
			throw new RemoteBackfillException('invalid_document', 'The outbox must be a JSON object.');
		}

		return $document;
	}

	private function absoluteUrl(string $url): string
	{
		$url = trim($url);
		$parts = parse_url($url);
		if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
			throw new RemoteBackfillException('invalid_outbox', 'The outbox must be an absolute URL.');
		}

		$scheme = strtolower($parts['scheme']);
		if (!in_array($scheme, ['http', 'https'], true)) {
			throw new RemoteBackfillException('invalid_outbox', 'The outbox must use HTTP or HTTPS.');
		}

		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new RemoteBackfillException('invalid_outbox', 'The outbox must not carry credentials.');
		}

		return $url;
	}

	private function sameOrigin(string $base, string $url): string
	{
		$url = $this->absoluteUrl($url);
		$baseParts = parse_url($base);
		$urlParts = parse_url($url);
		if ($baseParts === false || $urlParts === false) {
			throw new RemoteBackfillException('invalid_outbox', 'A pagination URL is invalid.');
		}

		$baseScheme = strtolower((string) ($baseParts['scheme'] ?? ''));
		$urlScheme = strtolower((string) ($urlParts['scheme'] ?? ''));
		$baseHost = strtolower((string) ($baseParts['host'] ?? ''));
		$urlHost = strtolower((string) ($urlParts['host'] ?? ''));
		$basePort = $this->port($baseParts);
		$urlPort = $this->port($urlParts);

		if ($baseScheme !== $urlScheme || $baseHost !== $urlHost || $basePort !== $urlPort) {
			throw new RemoteBackfillException(
				'pagination_scope',
				'Outbox pagination must stay on the outbox origin.',
			);
		}

		return $url;
	}

	/**
	 * @param array<string, mixed> $parts
	 */
	private function port(array $parts): int
	{
		$port = $parts['port'] ?? null;
		if (is_int($port)) {
			return $port;
		}

		return strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80;
	}
}
