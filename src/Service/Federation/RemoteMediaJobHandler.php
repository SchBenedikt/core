<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteAttachment;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;
use InvalidArgumentException;

use function count;
use function is_array;
use function is_string;

/**
 * Imports the remote media one accepted post advertised.
 *
 * The job is a hint, not an order: before any network access the post is
 * re-read by its activity id and must still exist, be live and carry the
 * object id the job was scheduled for. A stale, deleted or mismatched job
 * therefore costs one database read and exits — the same re-verification
 * rule the link-preview handler follows, so a replayed or delayed payload
 * cannot attach media to a post that no longer qualifies for it.
 *
 * Revisions are additive, not exclusive: media import unions the candidates
 * of every revision with the links already stored, deduplicated by source
 * URL, exactly like the synchronous path did. A job for an older revision
 * therefore still converges instead of racing a newer one.
 */
final class RemoteMediaJobHandler implements JobHandler
{
	public function __construct(
		private readonly RemotePostRepository $remotePosts,
		private readonly ?RemoteMediaService $media,
	) {
	}

	public function handle(Job $job): void
	{
		if ($this->media === null) {
			return;
		}

		$activityId = $job->payload['activity_id'] ?? null;
		$objectId = $job->payload['object_id'] ?? null;
		$attachments = $job->payload['attachments'] ?? null;
		$revalidate = ($job->payload['revalidate'] ?? null) === true;

		if (!is_string($activityId) || $activityId === ''
			|| !is_string($objectId) || $objectId === ''
			|| !is_array($attachments)
			|| count($attachments) > RemoteMediaService::MAX_ATTACHMENTS
		) {
			throw new InvalidJobPayloadException(
				'A remote media job needs an activity id, an object id and a bounded attachment list.',
			);
		}

		$post = $this->remotePosts->findByActivityId($activityId);
		if ($post === null || $post->deletedAt !== null || $post->objectId !== $objectId) {
			return;
		}

		$candidates = [];
		foreach ($attachments as $entry) {
			$candidates[] = $this->candidate($entry);
		}

		$this->media->importCandidates($post, $candidates, $revalidate);

		// Emoji icons travel no payload: the tag rows the revision stored
		// name their remote URLs, so the handler re-reads them and fetches
		// only what is still missing. A no-op when the post has none.
		$this->media->importEmojiIcons($post);
	}

	/**
	 * @return RemoteAttachment
	 */
	private function candidate(mixed $entry): RemoteAttachment
	{
		if (!is_array($entry) || !is_string($entry['url'] ?? null)) {
			throw new InvalidJobPayloadException('A remote media job attachment needs a URL.');
		}

		$mimeType = $entry['mime_type'] ?? null;
		$altText = $entry['alt_text'] ?? null;
		$kind = $entry['kind'] ?? null;
		if (($mimeType !== null && !is_string($mimeType))
			|| ($altText !== null && !is_string($altText))
			|| ($kind !== null && !is_string($kind))
		) {
			throw new InvalidJobPayloadException('A remote media job attachment has a non-string field.');
		}

		$mediaKind = null;
		if ($kind !== null) {
			$mediaKind = MediaKind::tryFrom($kind);
			if ($mediaKind === null) {
				throw new InvalidJobPayloadException('A remote media job attachment has an unknown kind.');
			}
		}

		try {
			return new RemoteAttachment($entry['url'], $mimeType, $altText, $mediaKind);
		} catch (InvalidArgumentException $exception) {
			throw new InvalidJobPayloadException('A remote media job attachment is invalid.', 0, $exception);
		}
	}
}
