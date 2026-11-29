<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\LinkCard;

use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkExtractor;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Service\Federation\LinkPreviewFetcher;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Core\Service\Federation\RemoteMediaException;
use AlohaSocial\Core\Service\Federation\RemoteMediaFetcher;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\Time;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function in_array;
use function is_int;
use function is_string;

/**
 * Fetches and stores the preview of one post's first link.
 *
 * The job is a hint, not an order: before any network access the post is
 * re-read and must still be live, at the same revision, publicly
 * dereferenceable and still leading with the same normalized URL. A stale or
 * restricted job therefore costs one database read and exits — the privacy
 * gate cannot be bypassed by a replayed or delayed payload.
 *
 * Fetch failures fall into two classes. Permanent ones (unsafe URL, blocked
 * address, bad redirect, oversized or missing page) complete the job without
 * a card; transient transport ones are rethrown so the queue retries within
 * its attempt budget.
 */
final class LinkPreviewJobHandler implements JobHandler
{
	/**
	 * Reasons worth another attempt; everything else is permanent.
	 *
	 * @var list<string>
	 */
	private const RETRYABLE_REASONS = [
		'link_preview_timeout',
		'link_preview_fetch_failed',
		'link_preview_dns_failed',
		'link_preview_http_error',
	];

	public function __construct(
		private readonly PostRepository $posts,
		private readonly LinkCardRepository $cards,
		private readonly ?LinkPreviewFetcher $fetcher,
		private readonly Clock $clock,
		private readonly LoggerInterface $logger = new NullLogger(),
		private readonly ?RemoteMediaFetcher $mediaFetcher = null,
		private readonly ?MediaService $media = null,
	) {
	}

	public function handle(Job $job): void
	{
		$postId = $job->payload['post_id'] ?? null;
		$revision = $job->payload['revision'] ?? null;
		$url = $job->payload['url'] ?? null;

		if (!is_string($postId) || $postId === ''
			|| !is_int($revision) || $revision < 1
			|| !is_string($url) || $url === ''
		) {
			throw new InvalidJobPayloadException('A link preview job needs a post id, a revision and a URL.');
		}

		if ($this->fetcher === null || !$this->fetcher->enabled()) {
			return;
		}

		$post = $this->posts->find($postId);
		if ($post === null
			|| $post->isDeleted()
			|| $post->revision !== $revision
			|| !$post->visibility->isPubliclyVisible()
		) {
			return;
		}

		// The stored URL must still be the first link of the live content;
		// anything else means the payload is stale.
		if (LinkExtractor::first($post->content) !== $url) {
			return;
		}

		try {
			$result = $this->fetcher->fetch($url);
		} catch (RemoteFetchException $exception) {
			if (in_array($exception->reason, self::RETRYABLE_REASONS, true)) {
				throw $exception;
			}

			$this->logger->info('Link preview fetch refused.', [
				'post_id' => $postId,
				'url' => $url,
				'reason' => $exception->reason,
			]);

			return;
		}

		$metadata = LinkPreviewParser::parse($result->body, $url);
		if ($metadata === null) {
			$this->logger->info('Link preview page carried no usable metadata.', [
				'post_id' => $postId,
				'url' => $url,
			]);

			return;
		}

		$imageAttachmentId = $this->importImage($post->authorId, $metadata->imageUrl);

		$this->cards->put(new LinkCard(
			postId: $post->id,
			revision: $post->revision,
			url: $url,
			fetchedAt: Time::toSecondPrecision($this->clock->now()),
			title: $metadata->title,
			description: $metadata->description,
			imageAttachmentId: $imageAttachmentId,
		));
	}

	/**
	 * Imports the advertised preview image through the same guarded media
	 * path as remote attachments, so clients only ever load our own media
	 * URL — never the origin server that published the page.
	 */
	private function importImage(string $ownerId, ?string $imageUrl): ?string
	{
		if ($imageUrl === null || $this->media === null || $this->mediaFetcher === null) {
			return null;
		}

		try {
			$result = $this->mediaFetcher->fetch($imageUrl);
			$attachment = $this->media->upload(
				$ownerId,
				$result->body,
				null,
				$result->contentType,
				$imageUrl,
			);
		} catch (RemoteMediaException|ValidationException $exception) {
			$this->logger->info('Link preview image was not imported.', [
				'image_url' => $imageUrl,
				'reason' => $exception->getMessage(),
			]);

			return null;
		} catch (\Throwable $exception) {
			$this->logger->warning('Link preview image import failed.', [
				'image_url' => $imageUrl,
				'error' => $exception->getMessage(),
			]);

			return null;
		}

		return $attachment->id;
	}
}
