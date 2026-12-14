<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteAttachment;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiTag;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\MonotonicClock;
use AlohaSocial\Core\Platform\Clock\SystemMonotonicClock;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ValidationException;
use Psr\Log\LoggerInterface;

use function array_filter;
use function array_key_exists;
use function ceil;
use function max;
use function min;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function hash;
use function in_array;
use function mb_strlen;
use function is_array;
use function is_string;
use function mb_substr;
use function parse_url;
use function str_contains;
use function str_starts_with;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Imports images advertised by an incoming remote object.
 *
 * The post is already stored when this runs. Every attachment is an
 * independent best-effort unit: one bad URL, response or image must not remove
 * the post or the attachments that worked. A local attachment is reused by its
 * remote source URL, which makes repeated deliveries idempotent.
 */
final class RemoteMediaService
{
	public const MAX_ATTACHMENTS = 10;

	/**
	 * Total wall budget for one post's import pass, across all candidates.
	 * Each fetch is additionally bounded by the fetcher timeout and (since
	 * the fetcher deadline fix) the redirects inside it; without a summed
	 * budget ten slow attachments could occupy a worker well past the job
	 * reservation TTL. Exhaustion skips the remaining candidates with the
	 * stable `remote_media_timeout` reason; already-linked media still
	 * links, and the retryable failure requeues the job, whose retry gets
	 * a fresh budget (linked candidates reuse their local copies).
	 */
	public const POST_IMPORT_BUDGET_SECONDS = 30;

	private const MAX_INSPECTED_ATTACHMENTS = 64;

	/**
	 * Fetch failures worth another queue attempt; everything else is
	 * permanent for this delivery. Mirrors the link-preview retry set.
	 *
	 * @var list<string>
	 */
	private const RETRYABLE_REASONS = [
		'remote_media_timeout',
		'remote_media_fetch_failed',
		'remote_media_dns_failed',
		'remote_media_http_error',
	];

	private readonly MonotonicClock $monotonicClock;

	public function __construct(
		private readonly RemoteMediaFetcher $fetcher,
		private readonly MediaService $media,
		private readonly RemotePostRepository $remotePosts,
		private readonly LoggerInterface $logger,
		private readonly JobQueue $queue,
		private readonly ?RemoteEmojiRepository $emojis = null,
		?MonotonicClock $monotonicClock = null,
	) {
		$this->monotonicClock = $monotonicClock ?? new SystemMonotonicClock();
	}

	/**
	 * Queues the media import for an accepted post instead of fetching
	 * inline. Only the parsed candidates travel in the payload: they are
	 * bounded (at most {@see MAX_ATTACHMENTS} entries of bounded strings),
	 * so the job stays small and carries no copy of the ActivityPub object.
	 *
	 * The job is a hint, not an order: {@see RemoteMediaJobHandler}
	 * re-validates the stored post before any network access, and the import
	 * itself deduplicates by source URL, so a stale or repeated job converges
	 * on the same links.
	 *
	 * @param mixed $object the embedded ActivityPub object; anything else schedules nothing
	 */
	public function schedule(RemotePost $post, mixed $object): void
	{
		// The advertised set is stored with the revision so a queued import
		// can tell which URLs the newest applied revision still carries: a
		// job queued by an older revision must not re-link media a later
		// edit removed. A revision without an attachments field leaves the
		// stored set untouched, which keeps earlier candidates valid. This
		// bookkeeping is not fetching, so it also runs while remote media
		// is disabled.
		$advertised = $this->advertisedUrls($object);

		// A stored advertised set means an earlier revision already ran
		// schedule(): this delivery is an update, so the queued import
		// revalidates the bytes behind URLs it already imported instead of
		// trusting the first fetch forever.
		$hadRevision = ($this->remotePosts->mediaUrlsFor([$post->activityId])[$post->activityId] ?? null) !== null;

		if ($advertised !== null) {
			$this->remotePosts->setMediaUrls($post->activityId, $advertised);
		}

		if (!$this->fetcher->enabled()) {
			return;
		}

		// Emoji tag metadata is stored with the revision, like the advertised
		// media set above: it is bookkeeping, not fetching, so it is safe
		// inside the write transaction. Icon bytes stay the queued job's
		// work — {@see importEmojiIcons()} fills them in afterwards.
		$emojiPending = $this->storeEmojiTags($post, $object);

		$candidates = $this->candidates($post, $object);
		if ($candidates === [] && !$emojiPending && $post->kind === RemotePostKind::Boost) {
			// A boost mirrors the original's stored links rather than the
			// announcer's embedded copy, so an announce that carries no
			// attachments of its own still needs the mirror pass when the
			// original already shows media. While the original has none, its
			// own import mirrors onto the boost instead.
			$original = $this->remotePosts->findPostByObjectId($post->objectId);
			if ($original === null
				|| ($this->remotePosts->attachmentIdsFor([$original->activityId])[$original->activityId] ?? []) === []
			) {
				return;
			}
		} elseif ($candidates === [] && !$emojiPending) {
			return;
		}

		$attachments = [];
		foreach ($candidates as $candidate) {
			$entry = ['url' => $candidate->url];
			if ($candidate->declaredMimeType !== null) {
				$entry['mime_type'] = $candidate->declaredMimeType;
			}
			if ($candidate->altText !== null) {
				$entry['alt_text'] = $candidate->altText;
			}
			if ($candidate->kind !== null) {
				$entry['kind'] = $candidate->kind->value;
			}
			$attachments[] = $entry;
		}

		$this->queue->push(JobType::REMOTE_MEDIA_IMPORT, [
			'activity_id' => $post->activityId,
			'object_id' => $post->objectId,
			'revalidate' => $hadRevision,
			'attachments' => $attachments,
		]);
	}

	/**
	 * @param mixed $object the embedded ActivityPub object; anything else is ignored
	 */
	public function import(RemotePost $post, mixed $object): void
	{
		if (!$this->fetcher->enabled()) {
			return;
		}

		$this->storeEmojiTags($post, $object);
		$this->importEmojiIcons($post);
		// The outbox backfill repairs missing media; it is not a revision, so
		// already-imported attachments are reused by source URL without a
		// conditional re-fetch.
		$this->importCandidates($post, $this->candidates($post, $object));
	}

	/**
	 * Reconciles the stored attachment links with one applied revision.
	 *
	 * Runs synchronously inside the revision's transaction: a remote edit
	 * that drops an attachment unlinks it here, before any queued import can
	 * observe the change, and live boosts of the same object mirror the
	 * reconciled set exactly like they mirror content. Alt text carried by
	 * the protocol updates the already-imported attachment; media not yet
	 * fetched stays the queued import's job.
	 *
	 * Removal is deliberately conservative: only attachments whose recorded
	 * source URL is absent from the revision's advertised set are dropped,
	 * and a row still linked by another post or boost is kept — the blob is
	 * discarded only once nothing references it.
	 *
	 * @param mixed $object the revision's embedded object; a revision
	 *                      without an attachments field changes nothing
	 */
	public function reconcile(RemotePost $post, mixed $object): void
	{
		$advertised = $this->advertisedUrls($object);
		if ($advertised === null || $post->deletedAt !== null) {
			return;
		}

		$activityId = $post->activityId;
		$currentIds = $this->remotePosts->attachmentIdsFor([$activityId])[$activityId] ?? [];

		// Alt text is per link, not per attachment: the map the stored rows
		// carry is the baseline every kept link starts from, and the revision's
		// own candidates overwrite the entries they re-declare — including a
		// cleared description, which an absent candidate never produces.
		$priorAlts = $this->remotePosts->attachmentAltTextsFor([$activityId])[$activityId] ?? [];
		$altTexts = [];

		$kept = [];
		$removed = [];
		foreach ($currentIds as $attachmentId) {
			$attachment = $this->media->find($attachmentId);
			if ($attachment === null) {
				// A dangling link row is dropped with the rest.
				continue;
			}

			if ($attachment->sourceUrl !== null && !in_array($attachment->sourceUrl, $advertised, true)) {
				$removed[] = $attachment;

				continue;
			}

			$kept[] = $attachmentId;
			$altTexts[$attachmentId] = $priorAlts[$attachmentId] ?? null;
		}

		// Candidates resolve media an earlier import already stored; the
		// queued job still owns fetching what is missing.
		foreach ($this->candidates($post, $object) as $candidate) {
			$existing = $this->media->findBySourceUrl($candidate->url);
			if ($existing === null) {
				continue;
			}

			$linked = in_array($existing->id, $kept, true);
			if (!$linked && count($kept) < self::MAX_ATTACHMENTS) {
				$kept[] = $existing->id;
				$linked = true;
			}

			if ($linked) {
				$altTexts[$existing->id] = $candidate->altText;
			}
		}

		$altsChanged = false;
		foreach ($kept as $attachmentId) {
			$before = array_key_exists($attachmentId, $priorAlts) ? $priorAlts[$attachmentId] : null;
			$after = $altTexts[$attachmentId] ?? null;
			if ($before !== $after) {
				$altsChanged = true;
				break;
			}
		}

		if ($kept !== $currentIds || $altsChanged) {
			$this->remotePosts->linkAttachments($activityId, $kept, $altTexts);
		}

		// Boost rows snapshot the announced object, so their attachment
		// links mirror the original's reconciled set — the same rule the
		// content snapshot already follows.
		foreach ($this->remotePosts->boostsForObject($post->objectId) as $boost) {
			$this->mirrorAttachmentLinks($boost->activityId, $kept, $altTexts);
		}

		foreach ($removed as $attachment) {
			try {
				if (!$this->media->isAttachedToPost($attachment)) {
					$this->media->discard($attachment);
				}
			} catch (\Throwable $exception) {
				$this->logger->warning('A removed remote attachment could not be cleaned up.', [
					'activity_id' => $activityId,
					'attachment_id' => $attachment->id,
					'reason' => 'remote_media_cleanup_failed',
					'error' => $exception->getMessage(),
				]);
			}
		}
	}

	/**
	 * Fetches and links one bounded candidate list for a stored post.
	 *
	 * Used by the outbox backfill with candidates parsed from the delivered
	 * object, and by {@see RemoteMediaJobHandler} with candidates carried in
	 * the job payload. Import is additive: links from earlier revisions are
	 * kept and every candidate resolves through the source-URL dedup, so a
	 * job for an older revision still converges instead of clobbering newer
	 * links.
	 *
	 * @param list<RemoteAttachment> $candidates
	 * @param bool $revalidate       when true, an attachment already stored for
	 *                               a candidate URL is re-fetched conditionally
	 *                               and replaced if the remote bytes changed;
	 *                               used by revision-driven imports
	 *
	 * @throws RemoteMediaException when a transient fetch failure remains after
	 *         every candidate was attempted; the queue retries the job
	 */
	public function importCandidates(RemotePost $post, array $candidates, bool $revalidate = false): void
	{
		if (!$this->fetcher->enabled()) {
			return;
		}

		if ($post->kind === RemotePostKind::Boost) {
			// A boost snapshots the announced object: its media links mirror
			// the original post's stored set, never the announcer's embedded
			// copy, which may be stale. Without a stored original — a boost
			// of a local post — the candidates below import as before.
			$original = $this->remotePosts->findPostByObjectId($post->objectId);
			if ($original !== null) {
				$originalIds = $this->remotePosts->attachmentIdsFor([$original->activityId])[$original->activityId] ?? [];
				$originalAlts = $this->remotePosts->attachmentAltTextsFor([$original->activityId])[$original->activityId] ?? [];
				$this->mirrorAttachmentLinks($post->activityId, $originalIds, $originalAlts);

				return;
			}
		}

		// Only URLs the newest applied revision still advertises may be
		// linked: a job queued by an older revision converges on the stored
		// set instead of re-adding media a later edit removed. Activities
		// whose revision never carried an attachments field have no stored
		// set and stay additive.
		$advertised = $this->remotePosts->mediaUrlsFor([$post->activityId])[$post->activityId] ?? null;
		if ($advertised !== null) {
			$candidates = array_values(array_filter(
				$candidates,
				static fn (RemoteAttachment $candidate): bool => in_array($candidate->url, $advertised, true),
			));
		}

		if ($candidates === []) {
			return;
		}

		// Keep links from an earlier successful import. A transient failure on
		// one URL during a repeat or backfill must not orphan an already local
		// copy or make the post lose an attachment it previously showed.
		$existingIds = $this->remotePosts->attachmentIdsFor([$post->activityId])[$post->activityId] ?? [];
		$priorAlts = $this->remotePosts->attachmentAltTextsFor([$post->activityId])[$post->activityId] ?? [];
		$linkedIds = $existingIds;
		$altTexts = [];
		foreach ($existingIds as $attachmentId) {
			$altTexts[$attachmentId] = $priorAlts[$attachmentId] ?? null;
		}
		$created = [];
		$retryable = null;
		$deadline = $this->monotonicClock->monotonicSeconds() + self::POST_IMPORT_BUDGET_SECONDS;
		$budgetExhausted = false;

		foreach ($candidates as $candidate) {
			try {
				$existing = $this->media->findBySourceUrl($candidate->url);
				if ($existing !== null) {
					if ($revalidate) {
						$existing = $this->refreshIfChanged($post, $candidate, $existing);
					}

					$linkedIds[] = $existing->id;
					// The link row, not the shared attachment, carries this
					// post's description: two posts may reference one remote
					// object with different alt text.
					$altTexts[$existing->id] = $candidate->altText;

					continue;
				}

				if ($budgetExhausted) {
					$this->skip($post, $candidate->url, 'remote_media_timeout', 'The per-post remote media import budget was exhausted.');
					$retryable ??= new RemoteMediaException('remote_media_timeout', 'The per-post remote media import budget was exhausted.');

					continue;
				}

				$remaining = (int) ceil($deadline - $this->monotonicClock->monotonicSeconds());
				if ($remaining < 1) {
					$budgetExhausted = true;
					$this->skip($post, $candidate->url, 'remote_media_timeout', 'The per-post remote media import budget was exhausted.');
					$retryable ??= new RemoteMediaException('remote_media_timeout', 'The per-post remote media import budget was exhausted.');

					continue;
				}

				$result = $this->fetcher->fetch($candidate->url, $candidate->kind, timeoutSeconds: $remaining);
				$attachment = $this->media->upload(
					$post->actorId,
					$result->body,
					$candidate->altText,
					$candidate->declaredMimeType ?? $result->contentType,
					$candidate->url,
				);
				$this->media->recordRemoteSource(
					$candidate->url,
					$result->etag,
					$result->lastModified,
					hash('sha256', $result->body),
				);

				$linkedIds[] = $attachment->id;
				$altTexts[$attachment->id] = $candidate->altText;
				$created[] = $attachment;
			} catch (RemoteMediaException $exception) {
				$this->skip($post, $candidate->url, $exception->reason, $exception->getMessage());
				if ($retryable === null && in_array($exception->reason, self::RETRYABLE_REASONS, true)) {
					$retryable = $exception;
				}
			} catch (ValidationException $exception) {
				$this->skip($post, $candidate->url, 'remote_media_invalid_image', $exception->getMessage());
			} catch (\Throwable $exception) {
				$this->skip($post, $candidate->url, 'remote_media_import_failed', $exception->getMessage());
			}
		}

		if ($linkedIds === []) {
			// A post with no importable media is still a valid post. Do not
			// replace links that an earlier successful import created. A
			// transient failure still propagates so the queue can retry.
			if ($retryable !== null) {
				throw $retryable;
			}

			return;
		}

		// The fetches took real time: a Delete may have landed while they
		// ran. Re-validate before linking so a removed post never gains new
		// attachments; blobs created by this attempt are discarded again.
		$current = $this->remotePosts->findByActivityId($post->activityId);
		if ($current === null || $current->deletedAt !== null) {
			$this->discardCreated($post, $created);

			return;
		}

		$linked = null;
		try {
			$linked = array_values(array_unique($linkedIds));
			$this->remotePosts->linkAttachments($post->activityId, $linked, $altTexts);
		} catch (\Throwable $exception) {
			$linked = null;
			$this->logger->error('Remote post attachments could not be linked.', [
				'activity_id' => $post->activityId,
				'reason' => 'remote_media_link_failed',
				'error' => $exception->getMessage(),
			]);

			// Only media created by this attempt is removed. An already
			// existing local copy is kept for the next delivery to reuse.
			$this->discardCreated($post, $created);
		}

		// Boost rows snapshot the announced object, so a successful import
		// on the original mirrors onto every live wrapper of the same
		// object — the same rule the content snapshot already follows.
		if ($linked !== null && $post->kind === RemotePostKind::Post) {
			$this->mirrorToBoosts($post, $linked, $altTexts);
		}

		if ($retryable !== null) {
			throw $retryable;
		}
	}

	/**
	 * Revalidates one already-imported remote object against its stored
	 * validators and refreshes the local copy when the bytes changed.
	 *
	 * A `304` answer, or a body whose fingerprint matches the recorded one,
	 * keeps the stored attachment untouched (only fresher validators are
	 * written). Different bytes go through the same probe-and-store pipeline
	 * as an upload, under the same attachment id, so every post link and its
	 * per-post alt text survive the refresh. A fetch or validation failure
	 * keeps the previous copy: a revision must never lose media to a bad
	 * answer.
	 *
	 * @throws RemoteMediaException on a transient fetch failure, so the
	 *         caller's retry accounting applies unchanged
	 */
	private function refreshIfChanged(
		RemotePost $post,
		RemoteAttachment $candidate,
		Attachment $existing,
	): Attachment {
		$source = $this->media->remoteSourceFor($candidate->url);
		$result = $this->fetcher->fetch(
			$candidate->url,
			$candidate->kind,
			$source?->etag,
			$source?->lastModified,
		);

		if ($result->notModified) {
			return $existing;
		}

		$fingerprint = hash('sha256', $result->body);
		if ($source?->fingerprint !== null && $source->fingerprint === $fingerprint) {
			$this->media->recordRemoteSource(
				$candidate->url,
				$result->etag,
				$result->lastModified,
				$fingerprint,
			);

			return $existing;
		}

		try {
			$updated = $this->media->replaceRemoteSource(
				$existing,
				$result->body,
				$candidate->declaredMimeType ?? $result->contentType,
				$post->actorId,
			);
		} catch (ValidationException $exception) {
			$this->skip($post, $candidate->url, 'remote_media_invalid_media', $exception->getMessage());

			return $existing;
		}

		$this->media->recordRemoteSource(
			$candidate->url,
			$result->etag,
			$result->lastModified,
			$fingerprint,
		);

		return $updated;
	}

	/**
	 * @param list<Attachment> $created
	 */
	private function discardCreated(RemotePost $post, array $created): void
	{
		foreach ($created as $attachment) {
			try {
				$this->media->discard($attachment);
			} catch (\Throwable $cleanupException) {
				$this->logger->error('A remote attachment could not be cleaned up.', [
					'activity_id' => $post->activityId,
					'attachment_id' => $attachment->id,
					'reason' => 'remote_media_cleanup_failed',
					'error' => $cleanupException->getMessage(),
				]);
			}
		}
	}

	/**
	 * Every media URL one object still advertises, or null when it does not
	 * carry a usable attachments field at all. A revision without the field
	 * keeps the stored links untouched; a present field — even an empty
	 * list — is authoritative for what the post still shows.
	 *
	 * Unlike {@see candidates()} this keeps every advertised URL, including
	 * entries the importer would skip, so a still-advertised attachment is
	 * never unlinked for being unimportable.
	 *
	 * @return list<string>|null
	 */
	private function advertisedUrls(mixed $object): ?array
	{
		if (!is_array($object)) {
			return null;
		}

		// Peers disagree on the field name; the plural wins when both are
		// present, matching {@see candidates()}.
		$raw = null;
		$present = false;
		foreach (['attachments', 'attachment'] as $field) {
			if (array_key_exists($field, $object)) {
				$present = true;
				$raw = $object[$field];
				break;
			}
		}

		if (!$present || !is_array($raw)) {
			return null;
		}

		// A single attachment object is a list of one.
		if ($raw !== [] && !array_is_list($raw)) {
			$raw = [$raw];
		}

		$urls = [];
		foreach ($raw as $entry) {
			if (count($urls) >= self::MAX_INSPECTED_ATTACHMENTS) {
				break;
			}

			$url = is_string($entry)
				? trim($entry)
				: (is_array($entry) ? $this->firstUrl($entry['url'] ?? null) : null);

			if ($url !== null && $url !== '' && !in_array($url, $urls, true)) {
				$urls[] = $url;
			}
		}

		return $urls;
	}

	/**
	 * Points one activity's attachment links at the given set when they
	 * differ. Failures are logged, not thrown: mirrored links are derived
	 * data the next revision or import converges again.
	 *
	 * @param list<string> $attachmentIds
	 * @param array<string, ?string>|null $altTexts per-attachment alt text;
	 *        null mirrors ids only and stores no per-link text
	 */
	private function mirrorAttachmentLinks(
		string $activityId,
		array $attachmentIds,
		?array $altTexts = null,
	): void {
		$attachmentIds = array_values(array_unique($attachmentIds));
		if ($this->linksMatch($activityId, $attachmentIds, $altTexts)) {
			return;
		}

		try {
			$this->remotePosts->linkAttachments($activityId, $attachmentIds, $altTexts);
		} catch (\Throwable $exception) {
			$this->logger->error('Remote post attachments could not be mirrored.', [
				'activity_id' => $activityId,
				'reason' => 'remote_media_link_failed',
				'error' => $exception->getMessage(),
			]);
		}
	}

	/**
	 * Whether the stored links already equal the desired set, alts included.
	 * A null `$altTexts` means "do not care": only the id order is compared.
	 *
	 * @param list<string> $attachmentIds
	 * @param array<string, ?string>|null $altTexts
	 */
	private function linksMatch(string $activityId, array $attachmentIds, ?array $altTexts): bool
	{
		if (($this->remotePosts->attachmentIdsFor([$activityId])[$activityId] ?? []) !== $attachmentIds) {
			return false;
		}

		if ($altTexts === null) {
			return true;
		}

		$stored = $this->remotePosts->attachmentAltTextsFor([$activityId])[$activityId] ?? [];
		foreach ($attachmentIds as $attachmentId) {
			$before = array_key_exists($attachmentId, $stored) ? $stored[$attachmentId] : null;
			$after = array_key_exists($attachmentId, $altTexts) ? $altTexts[$attachmentId] : null;
			if ($before !== $after) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Mirrors a post's attachment links onto every live boost of the same
	 * object, like the content snapshot refresh does for revisions.
	 *
	 * @param list<string> $attachmentIds
	 * @param array<string, ?string>|null $altTexts
	 */
	private function mirrorToBoosts(RemotePost $post, array $attachmentIds, ?array $altTexts = null): void
	{
		foreach ($this->remotePosts->boostsForObject($post->objectId) as $boost) {
			$this->mirrorAttachmentLinks($boost->activityId, $attachmentIds, $altTexts);
		}
	}

	/**
	 * Stores the `Emoji` tags one object advertises, resolving icon
	 * attachments that already exist locally. Fetching missing icons is
	 * deferred to {@see importEmojiIcons()} so this stays safe inside the
	 * write transaction.
	 *
	 * Like the advertised media set, the tag list belongs to the applied
	 * revision: an object carrying a `tag` field replaces the stored set —
	 * a revision that drops every Emoji tag clears it — while an object
	 * without the field leaves earlier tags untouched.
	 *
	 * @param mixed $object the embedded ActivityPub object
	 *
	 * @return bool whether a stored tag still waits for its icon import
	 */
	private function storeEmojiTags(RemotePost $post, mixed $object): bool
	{
		if ($this->emojis === null || !is_array($object) || !array_key_exists('tag', $object)) {
			return false;
		}

		$stored = [];
		$pending = false;
		foreach ($this->emojiTagCandidates($post, $object) as $position => $candidate) {
			$attachmentId = null;
			try {
				$attachmentId = $this->media->findBySourceUrl($candidate['icon_url'])?->id;
			} catch (\Throwable) {
				// A failed lookup only means the icon is not linked yet; the
				// queued import resolves it again outside the transaction.
			}

			if ($attachmentId === null) {
				$pending = true;
			}

			try {
				$stored[] = new RemoteEmojiTag(
					name: $candidate['name'],
					host: $candidate['host'],
					iconUrl: $candidate['icon_url'],
					attachmentId: $attachmentId,
					position: $position,
				);
			} catch (\Throwable) {
				// A candidate that passed parsing cannot fail construction;
				// skipping it keeps one bad row from losing the rest.
				continue;
			}
		}

		try {
			$this->emojis->replaceForActivity($post->activityId, $stored);
		} catch (\Throwable $exception) {
			$this->logger->error('Remote post emoji tags could not be stored.', [
				'activity_id' => $post->activityId,
				'reason' => 'remote_emoji_link_failed',
				'error' => $exception->getMessage(),
			]);
		}

		return $pending;
	}

	/**
	 * Fetches the icons stored emoji tags still miss and links them.
	 *
	 * Runs from the media job, outside the write transaction: the tag rows
	 * were stored by {@see storeEmojiTags()} and only their icon bytes are
	 * fetched here. Tags are re-read at run time, so a job queued by an
	 * older revision converges on the newest stored set instead of
	 * resurrecting removed shortcodes.
	 */
	public function importEmojiIcons(RemotePost $post): void
	{
		if ($this->emojis === null) {
			return;
		}

		$tags = $this->emojis->forActivity($post->activityId);
		if ($tags === []) {
			return;
		}

		$changed = false;
		foreach ($tags as $index => $tag) {
			if ($tag->attachmentId !== null) {
				continue;
			}

			$attachmentId = null;
			try {
				$existing = $this->media->findBySourceUrl($tag->iconUrl);
				if ($existing !== null) {
					$attachmentId = $existing->id;
				} else {
					$result = $this->fetcher->fetch($tag->iconUrl);
					$attachment = $this->media->upload(
						$post->actorId,
						$result->body,
						trim($tag->name, ':'),
						$result->contentType,
						$tag->iconUrl,
					);
					$attachmentId = $attachment->id;
				}
			} catch (RemoteMediaException $exception) {
				$this->skip($post, $tag->iconUrl, $exception->reason, $exception->getMessage());
			} catch (ValidationException $exception) {
				$this->skip($post, $tag->iconUrl, 'remote_media_invalid_image', $exception->getMessage());
			} catch (\Throwable $exception) {
				$this->skip($post, $tag->iconUrl, 'remote_media_import_failed', $exception->getMessage());
			}

			if ($attachmentId === null) {
				continue;
			}

			$tags[$index] = new RemoteEmojiTag(
				name: $tag->name,
				host: $tag->host,
				iconUrl: $tag->iconUrl,
				attachmentId: $attachmentId,
				position: $tag->position,
			);
			$changed = true;
		}

		if (!$changed) {
			return;
		}

		try {
			$this->emojis->replaceForActivity($post->activityId, $tags);
		} catch (\Throwable $exception) {
			$this->logger->error('Remote post emoji tags could not be stored.', [
				'activity_id' => $post->activityId,
				'reason' => 'remote_emoji_link_failed',
				'error' => $exception->getMessage(),
			]);
		}
	}

	/**
	 * The verified `Emoji` tags of an object, in document order.
	 *
	 * A tag is only a candidate when its name normalizes to the bounded
	 * shortcode form and its icon is an absolute https URL; anything else is
	 * unverified remote input and is skipped, not stored.
	 *
	 * @param array<string, mixed> $object
	 *
	 * @return list<array{name: string, host: string, icon_url: string, alt: string}>
	 */
	private function emojiTagCandidates(RemotePost $post, array $object): array
	{
		$rawTags = $object['tag'] ?? null;
		if (!is_array($rawTags)) {
			return [];
		}

		$candidates = [];
		$seen = [];
		$inspected = 0;

		foreach ($rawTags as $raw) {
			++$inspected;
			if ($inspected > self::MAX_INSPECTED_ATTACHMENTS) {
				break;
			}

			if (!is_array($raw)) {
				continue;
			}

			$type = $raw['type'] ?? null;
			if (is_string($type)) {
				$type = strtolower(trim($type));
				if (str_contains($type, '#')) {
					$type = substr($type, strrpos($type, '#') + 1);
				} elseif (str_contains($type, '/')) {
					$type = substr($type, (int) strrpos($type, '/') + 1);
				}
			}

			if ($type !== 'emoji') {
				continue;
			}

			$name = $raw['name'] ?? null;
			if (!is_string($name)) {
				continue;
			}

			$name = trim($name);
			if (!str_starts_with($name, ':')) {
				$name = ':' . $name . ':';
			}

			if (!RemoteEmoji::isShortcode($name) || isset($seen[$name])) {
				continue;
			}

			$icon = $raw['icon'] ?? null;
			$url = is_array($icon) ? ($icon['url'] ?? null) : null;
			if (!is_string($url) || !RemoteEmoji::isSafeIconUrl($url)) {
				$this->skip($post, null, 'remote_media_invalid_url', 'An emoji tag icon is not a safe https URL.');

				continue;
			}

			$host = RemoteEmojiTag::hostSuffix($name);
			if ($host === null) {
				$host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
			}
			if ($host === '') {
				continue;
			}

			if (count($candidates) >= RemoteEmojiRepository::MAX_TAGS_PER_ACTIVITY) {
				break;
			}

			$seen[$name] = true;
			$candidates[] = [
				'name' => $name,
				'host' => strtolower($host),
				'icon_url' => $url,
				'alt' => trim($name, ':'),
			];
		}

		return $candidates;
	}

	/**
	 * @return list<RemoteAttachment>
	 */
	private function candidates(RemotePost $post, mixed $object): array
	{
		if (!is_array($object)) {
			return [];
		}

		// Peers disagree on the field name: Mastodon and this core's own
		// outbound notes use the singular `attachment`, others the plural
		// `attachments`. The plural wins when both are present.
		$rawAttachments = null;
		foreach (['attachments', 'attachment'] as $field) {
			if (array_key_exists($field, $object)) {
				$rawAttachments = $object[$field];
				break;
			}
		}

		if ($rawAttachments === null) {
			return [];
		}

		if (!is_array($rawAttachments)) {
			$this->skip($post, null, 'remote_media_invalid_metadata', 'The attachments field is not a list.');

			return [];
		}

		// A single attachment object is a list of one.
		if ($rawAttachments !== [] && !array_is_list($rawAttachments)) {
			$rawAttachments = [$rawAttachments];
		}

		$candidates = [];
		$seen = [];
		$inspected = 0;

		foreach ($rawAttachments as $raw) {
			++$inspected;
			if ($inspected > self::MAX_INSPECTED_ATTACHMENTS) {
				$this->skip($post, null, 'remote_media_attachment_limit', 'Too many attachment entries were advertised.');
				break;
			}

			$candidate = $this->candidate($post, $raw);
			if ($candidate === null) {
				continue;
			}

			if (isset($seen[$candidate->url])) {
				continue;
			}

			if (count($candidates) >= self::MAX_ATTACHMENTS) {
				$this->skip(
					$post,
					$candidate->url,
					'remote_media_attachment_limit',
					'Only ' . self::MAX_ATTACHMENTS . ' attachments are imported per post.',
				);
				break;
			}

			$seen[$candidate->url] = true;
			$candidates[] = $candidate;
		}

		return $candidates;
	}

	private function candidate(RemotePost $post, mixed $raw): ?RemoteAttachment
	{
		if (is_string($raw)) {
			$url = trim($raw);

			return $this->candidateFromUrl($post, $url, null, null);
		}

		if (!is_array($raw)) {
			$this->skip($post, null, 'remote_media_invalid_metadata', 'An attachment entry is not an object.');

			return null;
		}

		$type = $raw['type'] ?? null;
		$typeKind = null;
		if (is_string($type)) {
			$type = strtolower(trim($type));
			if (str_contains($type, '#')) {
				$type = substr($type, strrpos($type, '#') + 1);
			} elseif (str_contains($type, '/')) {
				$type = substr($type, (int) strrpos($type, '/') + 1);
			}

			$typeKind = match ($type) {
				'image' => MediaKind::Image,
				'video' => MediaKind::Video,
				'audio' => MediaKind::Audio,
				'document' => null,
				default => false,
			};

			if ($typeKind === false) {
				$this->skip(
					$post,
					null,
					'remote_media_unsupported_type',
					'Only image, video, audio and document attachments are imported.',
				);

				return null;
			}
		} elseif ($type !== null) {
			$this->skip($post, null, 'remote_media_invalid_metadata', 'The attachment type is not a string.');

			return null;
		}

		$url = $this->firstUrl($raw['url'] ?? null);
		if ($url === null) {
			$this->skip($post, null, 'remote_media_invalid_url', 'The attachment has no usable URL.');

			return null;
		}

		$declared = null;
		foreach (['mediaType', 'mimeType'] as $key) {
			$value = $raw[$key] ?? null;
			if ($value === null) {
				continue;
			}

			if (!is_string($value)) {
				$this->skip($post, $url, 'remote_media_invalid_metadata', 'The declared media type is not a string.');

				return null;
			}

			$declared = strtolower(trim(explode(';', $value, 2)[0]));
			break;
		}

		if ($declared !== null && !in_array($declared, Attachment::ALLOWED_MIME_TYPES, true)) {
			$this->skip($post, $url, 'remote_media_unsupported_type', 'The declared media type is not supported.');

			return null;
		}

		if ($declared === null && $typeKind === null && $type === 'document') {
			$this->skip($post, $url, 'remote_media_unsupported_type', 'A document without a media type is not imported.');

			return null;
		}

		// The kind only selects the fetch bound; the probe decides what is
		// stored. A declared type is more specific than the ActivityStreams
		// type, so it wins when both are present.
		$kind = $declared !== null
			? (MediaKind::fromMimeType($declared) ?? $typeKind)
			: $typeKind;

		$altText = null;
		foreach (['name', 'summary'] as $key) {
			$value = $raw[$key] ?? null;
			if (is_string($value) && trim($value) !== '') {
				$altText = trim($value);
				break;
			}
		}

		if ($altText !== null) {
			$altText = mb_substr($altText, 0, Attachment::MAX_ALT_TEXT_LENGTH);
		}

		return $this->candidateFromUrl($post, $url, $declared, $altText, $kind);
	}

	private function candidateFromUrl(
		RemotePost $post,
		string $url,
		?string $declared,
		?string $altText,
		?MediaKind $kind = null,
	): ?RemoteAttachment {
		if ($url === '' || mb_strlen($url) > Attachment::MAX_SOURCE_URL_LENGTH) {
			$this->skip($post, null, 'remote_media_invalid_url', 'The attachment URL is empty or too long.');

			return null;
		}

		$parts = parse_url($url);
		if (!is_array($parts)
			|| !isset($parts['scheme'], $parts['host'])
			|| !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
			|| trim((string) $parts['host']) === ''
			|| isset($parts['user'])
			|| isset($parts['pass'])
		) {
			$this->skip($post, $url, 'remote_media_invalid_url', 'Only absolute http(s) media URLs are imported.');

			return null;
		}

		return new RemoteAttachment($url, $declared, $altText, $kind);
	}

	private function firstUrl(mixed $value): ?string
	{
		if (is_string($value)) {
			$value = trim($value);

			return $value === '' ? null : $value;
		}

		if (!is_array($value)) {
			return null;
		}

		if (isset($value['href']) && is_string($value['href'])) {
			$value = trim($value['href']);

			return $value === '' ? null : $value;
		}

		foreach ($value as $entry) {
			if (is_string($entry) && trim($entry) !== '') {
				return trim($entry);
			}

			if (is_array($entry) && isset($entry['href']) && is_string($entry['href']) && trim($entry['href']) !== '') {
				return trim($entry['href']);
			}
		}

		return null;
	}

	private function skip(RemotePost $post, ?string $url, string $reason, string $message): void
	{
		$this->logger->warning('Skipping remote media attachment.', [
			'activity_id' => $post->activityId,
			'reason' => $reason,
			'url' => $url,
			'error' => $message,
		]);
	}
}
