<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteAttachment;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ValidationException;
use Psr\Log\LoggerInterface;

use function array_key_exists;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function in_array;
use function mb_strlen;
use function is_array;
use function is_string;
use function mb_substr;
use function parse_url;
use function str_contains;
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

	public function __construct(
		private readonly RemoteMediaFetcher $fetcher,
		private readonly MediaService $media,
		private readonly RemotePostRepository $remotePosts,
		private readonly LoggerInterface $logger,
		private readonly JobQueue $queue,
	) {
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
		if (!$this->fetcher->enabled()) {
			return;
		}

		$candidates = $this->candidates($post, $object);
		if ($candidates === []) {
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
			$attachments[] = $entry;
		}

		$this->queue->push(JobType::REMOTE_MEDIA_IMPORT, [
			'activity_id' => $post->activityId,
			'object_id' => $post->objectId,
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

		$this->importCandidates($post, $this->candidates($post, $object));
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
	 *
	 * @throws RemoteMediaException when a transient fetch failure remains after
	 *         every candidate was attempted; the queue retries the job
	 */
	public function importCandidates(RemotePost $post, array $candidates): void
	{
		if (!$this->fetcher->enabled() || $candidates === []) {
			return;
		}

		// Keep links from an earlier successful import. A transient failure on
		// one URL during a repeat or backfill must not orphan an already local
		// copy or make the post lose an attachment it previously showed.
		$existingIds = $this->remotePosts->attachmentIdsFor([$post->activityId])[$post->activityId] ?? [];
		$linkedIds = $existingIds;
		$created = [];
		$retryable = null;

		foreach ($candidates as $candidate) {
			try {
				$existing = $this->media->findBySourceUrl($candidate->url);
				if ($existing !== null) {
					$linkedIds[] = $existing->id;

					continue;
				}

				$result = $this->fetcher->fetch($candidate->url);
				$attachment = $this->media->upload(
					$post->actorId,
					$result->body,
					$candidate->altText,
					$candidate->declaredMimeType ?? $result->contentType,
					$candidate->url,
				);

				$linkedIds[] = $attachment->id;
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

		try {
			$this->remotePosts->linkAttachments($post->activityId, array_values(array_unique($linkedIds)));
		} catch (\Throwable $exception) {
			$this->logger->error('Remote post attachments could not be linked.', [
				'activity_id' => $post->activityId,
				'reason' => 'remote_media_link_failed',
				'error' => $exception->getMessage(),
			]);

			// Only media created by this attempt is removed. An already
			// existing local copy is kept for the next delivery to reuse.
			$this->discardCreated($post, $created);
		}

		if ($retryable !== null) {
			throw $retryable;
		}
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
		if (is_string($type)) {
			$type = strtolower(trim($type));
			if (str_contains($type, '#')) {
				$type = substr($type, strrpos($type, '#') + 1);
			} elseif (str_contains($type, '/')) {
				$type = substr($type, (int) strrpos($type, '/') + 1);
			}

			if (!in_array($type, ['image', 'document'], true)) {
				$this->skip($post, null, 'remote_media_unsupported_type', 'Only image attachments are imported.');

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
			$this->skip($post, $url, 'remote_media_unsupported_type', 'The declared media type is not a supported image type.');

			return null;
		}

		if ($declared === null && isset($type) && $type === 'document') {
			$this->skip($post, $url, 'remote_media_unsupported_type', 'A document without an image media type is not imported.');

			return null;
		}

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

		return $this->candidateFromUrl($post, $url, $declared, $altText);
	}

	private function candidateFromUrl(
		RemotePost $post,
		string $url,
		?string $declared,
		?string $altText,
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

		return new RemoteAttachment($url, $declared, $altText);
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
