<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use DateTimeImmutable;

/**
 * A remote-post repository that fails only at the attachment-link step.
 */
final class FailingRemotePostLinkRepository implements RemotePostRepository
{
	public function __construct(
		private readonly RemotePostRepository $inner,
	) {
	}

	public function allForExport(): array
	{
		return $this->inner->allForExport();
	}

	public function insert(RemotePost $post): void
	{
		$this->inner->insert($post);
	}

	public function upsert(RemotePost $post): void
	{
		$this->inner->upsert($post);
	}

	public function findByActivityId(string $activityId): ?RemotePost
	{
		return $this->inner->findByActivityId($activityId);
	}

	public function findByActivityIds(array $activityIds): array
	{
		return $this->inner->findByActivityIds($activityIds);
	}

	public function findPostByObjectId(string $objectId): ?RemotePost
	{
		return $this->inner->findPostByObjectId($objectId);
	}

	public function findPostsByObjectIds(array $objectIds): array
	{
		return $this->inner->findPostsByObjectIds($objectIds);
	}

	public function updatePostContent(
		string $objectId,
		string $actorId,
		string $content,
		?string $contentWarning,
		DateTimeImmutable $updatedAt,
		?Visibility $audience = null,
		?RemoteObjectType $objectType = null,
		?RemoteObjectMetadata $metadata = null,
		?RemoteReplyPolicy $replyPolicy = null,
		?array $hashtags = null,
	): bool {
		return $this->inner->updatePostContent(
			$objectId,
			$actorId,
			$content,
			$contentWarning,
			$updatedAt,
			$audience,
			$objectType,
			$metadata,
			$replyPolicy,
			$hashtags,
		);
	}

	public function softDeleteByActivityId(
		string $activityId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool {
		return $this->inner->softDeleteByActivityId($activityId, $actorId, $deletedAt);
	}

	public function softDeletePostByObjectId(
		string $objectId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool {
		return $this->inner->softDeletePostByObjectId($objectId, $actorId, $deletedAt);
	}

	public function softDeleteBoostsByObjectId(
		string $objectId,
		DateTimeImmutable $deletedAt,
	): int {
		return $this->inner->softDeleteBoostsByObjectId($objectId, $deletedAt);
	}

	public function timelineForActors(
		array $actorIds,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		return $this->inner->timelineForActors($actorIds, $limit, $before, $after);
	}

	/**
	 * @return list<RemotePost>
	 */
	public function publicPostsSince(DateTimeImmutable $since, int $limit): array
	{
		return $this->inner->publicPostsSince($since, $limit);
	}

	/**
	 * @return list<RemotePost>
	 */
	public function publicTimeline(
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array {
		return $this->inner->publicTimeline($limit, $before, $hideReplies);
	}

	/**
	 * @return list<RemotePost>
	 */
	public function hashtagTimeline(
		string $hashtag,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		return $this->inner->hashtagTimeline($hashtag, $limit, $before, $hideReplies, $after);
	}

	/**
	 * @param list<string> $hashtags
	 *
	 * @return list<RemotePost>
	 */
	public function followedHashtagTimeline(
		array $hashtags,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array {
		return $this->inner->followedHashtagTimeline($hashtags, $limit, $before, $hideReplies);
	}

	public function linkAttachments(string $activityId, array $attachmentIds, ?array $altTexts = null): void
	{
		throw new DatabaseException('The test link failure.');
	}

	public function attachmentIdsFor(array $activityIds): array
	{
		return $this->inner->attachmentIdsFor($activityIds);
	}

	public function attachmentAltTextsFor(array $activityIds): array
	{
		return $this->inner->attachmentAltTextsFor($activityIds);
	}

	public function setMediaUrls(string $activityId, array $mediaUrls): void
	{
		$this->inner->setMediaUrls($activityId, $mediaUrls);
	}

	public function mediaUrlsFor(array $activityIds): array
	{
		return $this->inner->mediaUrlsFor($activityIds);
	}

	public function replyCountsForObjects(array $objectIds): array
	{
		return $this->inner->replyCountsForObjects($objectIds);
	}

	/**
	 * @return list<RemotePost>
	 */
	public function boostsForObject(string $objectId): array
	{
		return $this->inner->boostsForObject($objectId);
	}

	public function boostsForObjectPage(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		return $this->inner->boostsForObjectPage($objectId, $limit, $before);
	}

	public function quotesForObject(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		return $this->inner->quotesForObject($objectId, $limit, $before);
	}

	public function boostCountsForObjects(array $objectIds): array
	{
		return $this->inner->boostCountsForObjects($objectIds);
	}

	/**
	 * @return list<RemotePost>
	 */
	public function postsForAttachment(string $attachmentId): array
	{
		return $this->inner->postsForAttachment($attachmentId);
	}

	public function isAttachmentLinked(string $attachmentId): bool
	{
		return $this->inner->isAttachmentLinked($attachmentId);
	}
}
