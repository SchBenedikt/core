<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\Media\NativeMediaProbe;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;
use AlohaSocial\Core\Platform\Media\MediaProbe;
use AlohaSocial\Core\Platform\Media\MediaProcessor;
use AlohaSocial\Core\Platform\Media\ProcessedMedia;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Core\Platform\Storage\StorageException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function in_array;
use function is_string;

/**
 * Runs the optional post-upload pipeline for one video attachment.
 *
 * The job is a hint, not an order: before any processing the row is re-read
 * and must still be a video in `pending` or `processing`. A deleted,
 * cancelled, finished or non-video attachment therefore costs one database
 * read and exits — the same re-verification rule the remote-media handler
 * follows, so a replayed or delayed payload cannot resurrect work the owner
 * already stopped.
 *
 * The stored original is re-probed before the processor sees it: bytes that
 * no longer match a playable video fail the run instead of producing a
 * ladder over corrupt input. Processor failures retry through the queue;
 * when the attempts are exhausted the attachment is marked `failed` with a
 * bounded reason and the job completes, so the dead-letter queue is not
 * spent on work that already recorded its outcome.
 */
final class MediaProcessingJobHandler implements JobHandler
{
	public function __construct(
		private readonly AttachmentRepository $attachments,
		private readonly BlobStore $blobs,
		private readonly MediaService $media,
		private readonly ?MediaProcessor $processor,
		private readonly ?MediaProbe $probe = null,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	public function handle(Job $job): void
	{
		$id = $job->payload['attachment_id'] ?? null;
		if (!is_string($id) || $id === '') {
			throw new InvalidMediaJobPayloadException(
				'A media processing job needs an attachment id.',
			);
		}

		$attachment = $this->attachments->find($id);
		if ($attachment === null || $attachment->kind !== MediaKind::Video) {
			return;
		}

		if (!in_array(
			$attachment->processingState,
			[MediaProcessingState::Pending, MediaProcessingState::Processing],
			true,
		)) {
			return;
		}

		$attempts = $job->attempts + 1;
		$processing = $attachment->processingState === MediaProcessingState::Pending
			? $this->media->beginProcessing($attachment, $attempts)
			: $this->resumeProcessing($attachment, $attempts);

		try {
			$processed = $this->process($processing);
			$this->media->completeProcessing($processing, $processed, $attempts);
		} catch (\Throwable $exception) {
			if ($attempts >= InMemoryJobQueue::MAX_ATTEMPTS) {
				$this->media->failProcessing($processing, 'media_processing_failed', $attempts);
				($this->logger ?? new NullLogger())->warning('Media processing failed permanently.', [
					'attachment_id' => $processing->id,
					'attempts' => $attempts,
					'reason' => 'media_processing_failed',
					'exception' => $exception,
				]);

				return;
			}

			throw $exception;
		}
	}

	/**
	 * A retried job finds the row already `processing`: the attempt counter
	 * still advances, but the transition itself is not repeated.
	 */
	private function resumeProcessing(Attachment $attachment, int $attempts): Attachment
	{
		$this->attachments->updateProcessing(
			$attachment->id,
			MediaProcessingState::Processing,
			null,
			$attempts,
		);

		return $attachment->withProcessing(MediaProcessingState::Processing, null, $attempts);
	}

	private function process(Attachment $attachment): ProcessedMedia
	{
		if ($this->processor === null) {
			// No ffmpeg on this host is not a failure: the original is the
			// product, so the run completes with no derived objects.
			return new ProcessedMedia();
		}

		try {
			$bytes = $this->blobs->read($attachment->storageKey);
		} catch (StorageException $exception) {
			throw new MediaProcessingRunException('media_source_unreadable', 0, $exception);
		}

		$probed = ($this->probe ?? new NativeMediaProbe())->probe($bytes);
		if ($probed === null || $probed->kind !== MediaKind::Video) {
			throw new MediaProcessingRunException('media_source_invalid');
		}

		return $this->processor->process($bytes, $probed);
	}
}
