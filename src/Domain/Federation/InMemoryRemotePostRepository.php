<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use DateTimeImmutable;

/**
 * Remote-post storage in memory, for tests and the reference assembly.
 *
 * It mirrors the SQL adapter's ordering, unique activity id and soft-delete
 * rules; the shared contract test is what keeps the two interchangeable.
 */
final class InMemoryRemotePostRepository implements RemotePostRepository, RemoteDomainCount
{
	public const MAX_ATTACHMENTS = 10;

	/**
	 * @var array<string, RemotePost>
	 */
	private array $posts = [];

	/**
	 * @var array<string, list<string>>
	 */
	private array $attachments = [];

	/**
	 * Per-link alt text, only for activities whose links were written with
	 * descriptions. An absent activity means "no per-link values recorded";
	 * {@see attachmentAltTextsFor()} still answers null for each of its links
	 * so both adapters agree on the shape.
	 *
	 * @var array<string, array<string, ?string>>
	 */
	private array $attachmentAlts = [];

	/**
	 * @var array<string, list<string>>
	 */
	private array $mediaUrls = [];

	public function insert(RemotePost $post): void
	{
		if (isset($this->posts[$post->activityId])) {
			throw new DatabaseException('The remote activity id already exists.');
		}

		$this->posts[$post->activityId] = $post;
	}

	public function upsert(RemotePost $post): void
	{
		$this->posts[$post->activityId] = $post;
	}

	public function findByActivityId(string $activityId): ?RemotePost
	{
		return $this->posts[$activityId] ?? null;
	}

	public function allForExport(): array
	{
		$posts = array_values($this->posts);
		usort($posts, static fn (RemotePost $a, RemotePost $b): int => [$a->publishedAt, $a->activityId] <=> [$b->publishedAt, $b->activityId]);

		return $posts;
	}

	public function findByActivityIds(array $activityIds): array
	{
		$posts = [];
		foreach ($activityIds as $activityId) {
			if (isset($this->posts[$activityId])) {
				$posts[$activityId] = $this->posts[$activityId];
			}
		}

		return $posts;
	}

	public function findPostByObjectId(string $objectId): ?RemotePost
	{
		foreach ($this->posts as $post) {
			if ($post->kind === RemotePostKind::Post
				&& $post->objectId === $objectId
				&& $post->deletedAt === null
			) {
				return $post;
			}
		}

		return null;
	}

	public function findPostsByObjectIds(array $objectIds): array
	{
		$posts = [];
		foreach ($objectIds as $objectId) {
			$post = $this->findPostByObjectId($objectId);
			if ($post !== null) {
				$posts[$objectId] = $post;
			}
		}

		return $posts;
	}

	/**
	 * @param list<string> $hashtags
	 */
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
		foreach ($this->posts as $activityId => $post) {
			if ($post->kind !== RemotePostKind::Post
				|| $post->objectId !== $objectId
				|| $post->actorId !== $actorId
				|| $post->deletedAt !== null
			) {
				continue;
			}

			// A revision that states no policy keeps the stored one: dropping
			// a restriction is not something an ambiguous update may do.
			$replyPolicy ??= $post->replyPolicy;

			$this->posts[$activityId] = $this->rebuilt(
				$post,
				$content,
				$contentWarning,
				$updatedAt,
				$audience ?? $post->audience,
				$objectType ?? $post->objectType,
				$metadata,
				$replyPolicy,
				$hashtags,
			);
			$this->refreshBoostSnapshots($objectId, $content, $contentWarning, $objectType, $metadata, $replyPolicy, $hashtags);

			return true;
		}

		return false;
	}

	/**
	 * Boost rows snapshot the announced revision; an edit of the original
	 * must reach every live wrapper or timelines keep showing stale content.
	 * @param list<string> $hashtags
	 */
	private function refreshBoostSnapshots(
		string $objectId,
		string $content,
		?string $contentWarning,
		?RemoteObjectType $objectType,
		?RemoteObjectMetadata $metadata,
		?RemoteReplyPolicy $replyPolicy,
		?array $hashtags = null,
	): void {
		foreach ($this->posts as $activityId => $post) {
			if ($post->kind === RemotePostKind::Boost
				&& $post->objectId === $objectId
				&& $post->deletedAt === null
				&& ($post->content !== $content
					|| $post->contentWarning !== $contentWarning
					|| ($objectType !== null && $post->objectType !== $objectType)
					|| $post->metadata != $metadata
					|| $post->replyPolicy != $replyPolicy
					|| ($hashtags !== null && $post->hashtags !== $hashtags))
			) {
				$this->posts[$activityId] = $this->rebuilt(
					$post,
					$content,
					$contentWarning,
					$post->updatedAt,
					$post->audience,
					$objectType ?? $post->objectType,
					$metadata,
					$replyPolicy ?? $post->replyPolicy,
					$hashtags,
				);
			}
		}
	}

	/**
	 * @param list<string> $hashtags
	 */
	private function rebuilt(
		RemotePost $post,
		string $content,
		?string $contentWarning,
		?DateTimeImmutable $updatedAt,
		?Visibility $audience,
		RemoteObjectType $objectType,
		?RemoteObjectMetadata $metadata,
		?RemoteReplyPolicy $replyPolicy = null,
		?array $hashtags = null,
	): RemotePost {
		return new RemotePost(
			activityId: $post->activityId,
			objectId: $post->objectId,
			actorId: $post->actorId,
			kind: $post->kind,
			content: $content,
			contentWarning: $contentWarning,
			publishedAt: $post->publishedAt,
			objectAuthorId: $post->objectAuthorId,
			deletedAt: $post->deletedAt,
			updatedAt: $updatedAt,
			objectType: $objectType,
			metadata: $metadata,
			quotedObjectId: $post->quotedObjectId,
			inReplyToId: $post->inReplyToId,
			audience: $audience,
			replyPolicy: $replyPolicy ?? $post->replyPolicy,
			hashtags: $hashtags ?? $post->hashtags,
		);
	}

	public function softDeleteBoostsByObjectId(
		string $objectId,
		DateTimeImmutable $deletedAt,
	): int {
		$removed = 0;
		foreach ($this->posts as $activityId => $post) {
			if ($post->kind === RemotePostKind::Boost
				&& $post->objectId === $objectId
				&& $post->deletedAt === null
			) {
				$this->posts[$activityId] = $this->deleted($post, $deletedAt);
				$removed++;
			}
		}

		return $removed;
	}

	public function softDeleteByActivityId(
		string $activityId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool {
		$post = $this->posts[$activityId] ?? null;
		if ($post === null || $post->actorId !== $actorId || $post->deletedAt !== null) {
			return false;
		}

		$this->posts[$activityId] = $this->deleted($post, $deletedAt);

		return true;
	}

	public function softDeletePostByObjectId(
		string $objectId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool {
		foreach ($this->posts as $activityId => $post) {
			if ($post->kind === RemotePostKind::Post
				&& $post->objectId === $objectId
				&& $post->actorId === $actorId
				&& $post->deletedAt === null
			) {
				$this->posts[$activityId] = $this->deleted($post, $deletedAt);

				return true;
			}
		}

		return false;
	}

	public function timelineForActors(
		array $actorIds,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		$wanted = array_fill_keys($actorIds, true);
		$posts = array_values(array_filter(
			$this->posts,
			static function (RemotePost $post) use ($wanted, $before, $after): bool {
				if ($post->deletedAt !== null || !isset($wanted[$post->actorId])) {
					return false;
				}

				if ($before !== null) {
					$older = $before instanceof TimelineCursor
						? ($post->publishedAt < $before->publishedAt
							|| ($post->publishedAt == $before->publishedAt && strcmp($post->activityId, $before->id) < 0))
						: $post->publishedAt < $before;
					if (!$older) {
						return false;
					}
				}

				if ($after !== null) {
					$newer = $after instanceof TimelineCursor
						? ($post->publishedAt > $after->publishedAt
							|| ($post->publishedAt == $after->publishedAt && strcmp($post->activityId, $after->id) > 0))
						: $post->publishedAt > $after;
					if (!$newer) {
						return false;
					}
				}

				return true;
			},
		));

		usort($posts, static function (RemotePost $a, RemotePost $b): int {
			$byTime = $b->publishedAt <=> $a->publishedAt;

			return $byTime !== 0 ? $byTime : strcmp($b->activityId, $a->activityId);
		});

		return array_slice($posts, 0, max(1, $limit));
	}

	public function publicPostsSince(DateTimeImmutable $since, int $limit): array
	{
		$posts = array_values(array_filter(
			$this->posts,
			static fn (RemotePost $post): bool => $post->deletedAt === null
				&& $post->kind === RemotePostKind::Post
				&& $post->audience === Visibility::Public
				&& $post->publishedAt >= $since,
		));

		usort($posts, static function (RemotePost $a, RemotePost $b): int {
			$byTime = $b->publishedAt <=> $a->publishedAt;

			return $byTime !== 0 ? $byTime : strcmp($b->activityId, $a->activityId);
		});

		return array_slice($posts, 0, max(1, $limit));
	}

	public function publicTimeline(
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array {
		return $this->federatedTimeline($limit, $before, $hideReplies);
	}

	public function hashtagTimeline(
		string $hashtag,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		return $this->federatedTimeline($limit, $before, $hideReplies, [$hashtag], null, $after);
	}

	public function followedHashtagTimeline(
		array $hashtags,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array {
		$wanted = array_fill_keys($hashtags, true);

		return $this->federatedTimeline($limit, $before, $hideReplies, null, $wanted);
	}

	/**
	 * The fail-closed federated corpus shared by the three timeline reads:
	 * live `Post` rows with a stored `public` audience, one row per object
	 * id (the newest live delivery wins), newest first.
	 *
	 * @param list<string>|null $singleTag when set, only this tag matches
	 * @param array<string, true>|null $tagSet when set, any of these tags match
	 *
	 * @return list<RemotePost>
	 */
	private function federatedTimeline(
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before,
		bool $hideReplies,
		?array $singleTag = null,
		?array $tagSet = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		// The same dedupe findPostByObjectId applies: among live post rows of
		// one object id the newest (published_at, activity_id) wins.
		$latest = [];
		foreach ($this->posts as $post) {
			if ($post->kind !== RemotePostKind::Post
				|| $post->deletedAt !== null
				|| $post->audience !== Visibility::Public
				|| ($hideReplies && $post->inReplyToId !== null)
			) {
				continue;
			}

			$current = $latest[$post->objectId] ?? null;
			if ($current === null
				|| $post->publishedAt > $current->publishedAt
				|| ($post->publishedAt == $current->publishedAt && strcmp($post->activityId, $current->activityId) > 0)
			) {
				$latest[$post->objectId] = $post;
			}
		}

		$posts = array_values(array_filter(
			$latest,
			static function (RemotePost $post) use ($singleTag, $tagSet): bool {
				if ($singleTag !== null) {
					return in_array($singleTag[0], $post->hashtags, true);
				}
				if ($tagSet !== null) {
					foreach ($post->hashtags as $hashtag) {
						if (isset($tagSet[$hashtag])) {
							return true;
						}
					}

					return false;
				}

				return true;
			},
		));

		$posts = array_values(array_filter(
			$posts,
			static fn (RemotePost $post): bool => $before === null || ($before instanceof TimelineCursor
				? ($post->publishedAt < $before->publishedAt
					|| ($post->publishedAt == $before->publishedAt && strcmp($post->activityId, $before->id) < 0))
				: $post->publishedAt < $before),
		));

		$posts = array_values(array_filter(
			$posts,
			static fn (RemotePost $post): bool => $after === null || ($after instanceof TimelineCursor
				? ($post->publishedAt > $after->publishedAt
					|| ($post->publishedAt == $after->publishedAt && strcmp($post->activityId, $after->id) > 0))
				: $post->publishedAt > $after),
		));

		usort(
			$posts,
			static fn (RemotePost $a, RemotePost $b): int => $b->publishedAt <=> $a->publishedAt
				?: strcmp($b->activityId, $a->activityId),
		);

		return array_slice($posts, 0, max(1, $limit));
	}

	public function linkAttachments(string $activityId, array $attachmentIds, ?array $altTexts = null): void
	{
		$attachmentIds = array_values(array_unique($attachmentIds));
		if (count($attachmentIds) > self::MAX_ATTACHMENTS) {
			throw new DatabaseException('Too many attachments for one remote post.');
		}

		if ($attachmentIds === []) {
			unset($this->attachments[$activityId], $this->attachmentAlts[$activityId]);

			return;
		}

		$this->attachments[$activityId] = $attachmentIds;

		if ($altTexts === null) {
			unset($this->attachmentAlts[$activityId]);

			return;
		}

		$alts = [];
		foreach ($attachmentIds as $attachmentId) {
			$alts[$attachmentId] = $altTexts[$attachmentId] ?? null;
		}
		$this->attachmentAlts[$activityId] = $alts;
	}

	public function remoteDomainCount(): int
	{
		$domains = [];
		foreach ($this->posts as $post) {
			if ($post->deletedAt !== null) {
				continue;
			}

			$host = parse_url($post->actorId, PHP_URL_HOST);
			if (is_string($host) && $host !== '') {
				$domains[strtolower($host)] = true;
			}
		}

		return count($domains);
	}

	public function postsForAttachment(string $attachmentId): array
	{
		$posts = [];
		foreach ($this->attachments as $activityId => $attachmentIds) {
			if (!in_array($attachmentId, $attachmentIds, true)) {
				continue;
			}

			$post = $this->posts[$activityId] ?? null;
			if ($post !== null) {
				$posts[] = $post;
			}
		}

		usort($posts, static function (RemotePost $a, RemotePost $b): int {
			$byTime = $b->publishedAt <=> $a->publishedAt;

			return $byTime !== 0 ? $byTime : strcmp($b->activityId, $a->activityId);
		});

		return $posts;
	}

	public function isAttachmentLinked(string $attachmentId): bool
	{
		foreach ($this->attachments as $attachmentIds) {
			if (in_array($attachmentId, $attachmentIds, true)) {
				return true;
			}
		}

		return false;
	}

	public function attachmentIdsFor(array $activityIds): array
	{
		$result = [];
		foreach (array_unique($activityIds) as $activityId) {
			if (isset($this->attachments[$activityId])) {
				$result[$activityId] = $this->attachments[$activityId];
			}
		}

		return $result;
	}

	public function attachmentAltTextsFor(array $activityIds): array
	{
		$result = [];
		foreach (array_unique($activityIds) as $activityId) {
			$ids = $this->attachments[$activityId] ?? null;
			if ($ids === null) {
				continue;
			}

			$alts = $this->attachmentAlts[$activityId] ?? [];
			$result[$activityId] = [];
			foreach ($ids as $attachmentId) {
				$result[$activityId][$attachmentId] = $alts[$attachmentId] ?? null;
			}
		}

		return $result;
	}

	public function setMediaUrls(string $activityId, array $mediaUrls): void
	{
		$mediaUrls = array_values(array_unique(array_filter(
			$mediaUrls,
			static fn (mixed $url): bool => is_string($url) && $url !== '',
		)));

		$this->mediaUrls[$activityId] = $mediaUrls;
	}

	public function mediaUrlsFor(array $activityIds): array
	{
		$result = [];
		foreach (array_unique($activityIds) as $activityId) {
			if (array_key_exists($activityId, $this->mediaUrls)) {
				$result[$activityId] = $this->mediaUrls[$activityId];
			}
		}

		return $result;
	}

	public function replyCountsForObjects(array $objectIds): array
	{
		$counts = array_fill_keys(array_values(array_unique($objectIds)), 0);
		foreach ($this->posts as $post) {
			if ($post->kind !== RemotePostKind::Post
				|| $post->deletedAt !== null
				|| $post->inReplyToId === null
				|| !array_key_exists($post->inReplyToId, $counts)
			) {
				continue;
			}

			$counts[$post->inReplyToId]++;
		}

		return $counts;
	}

	public function boostsForObject(string $objectId): array
	{
		$result = array_values(array_filter(
			$this->posts,
			static fn (RemotePost $post): bool => $post->kind === RemotePostKind::Boost
				&& $post->objectId === $objectId
				&& $post->deletedAt === null,
		));
		usort(
			$result,
			static fn (RemotePost $a, RemotePost $b): int => $a->publishedAt <=> $b->publishedAt
				?: strcmp($a->activityId, $b->activityId),
		);

		return $result;
	}

	public function boostsForObjectPage(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		// One member per actor: the newest live boost row wins, matching the
		// SQL adapter's NOT EXISTS dedupe on (published_at, activity_id).
		$latest = [];
		foreach ($this->posts as $post) {
			if ($post->kind !== RemotePostKind::Boost
				|| $post->objectId !== $objectId
				|| $post->deletedAt !== null
			) {
				continue;
			}

			$current = $latest[$post->actorId] ?? null;
			if ($current === null
				|| $post->publishedAt > $current->publishedAt
				|| ($post->publishedAt == $current->publishedAt && strcmp($post->activityId, $current->activityId) > 0)
			) {
				$latest[$post->actorId] = $post;
			}
		}

		$boosts = array_values(array_filter(
			$latest,
			static fn (RemotePost $post): bool => $before === null || ($before instanceof TimelineCursor
				? ($post->publishedAt < $before->publishedAt
					|| ($post->publishedAt == $before->publishedAt && strcmp($post->actorId, $before->id) < 0))
				: $post->publishedAt < $before),
		));

		usort(
			$boosts,
			static fn (RemotePost $a, RemotePost $b): int => $b->publishedAt <=> $a->publishedAt
				?: strcmp($b->actorId, $a->actorId),
		);

		return array_slice($boosts, 0, max(1, $limit));
	}

	public function quotesForObject(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		// One member per quoted post: the newest live row of an object id
		// wins, matching findPostByObjectId() and the SQL adapter's dedupe.
		$latest = [];
		foreach ($this->posts as $post) {
			if ($post->kind !== RemotePostKind::Post
				|| $post->quotedObjectId !== $objectId
				|| $post->deletedAt !== null
			) {
				continue;
			}

			$current = $latest[$post->objectId] ?? null;
			if ($current === null
				|| $post->publishedAt > $current->publishedAt
				|| ($post->publishedAt == $current->publishedAt && strcmp($post->activityId, $current->activityId) > 0)
			) {
				$latest[$post->objectId] = $post;
			}
		}

		$quotes = array_values(array_filter(
			$latest,
			static fn (RemotePost $post): bool => $before === null || ($before instanceof TimelineCursor
				? ($post->publishedAt < $before->publishedAt
					|| ($post->publishedAt == $before->publishedAt && strcmp($post->objectId, $before->id) < 0))
				: $post->publishedAt < $before),
		));

		usort(
			$quotes,
			static fn (RemotePost $a, RemotePost $b): int => $b->publishedAt <=> $a->publishedAt
				?: strcmp($b->objectId, $a->objectId),
		);

		return array_slice($quotes, 0, max(1, $limit));
	}

	public function boostCountsForObjects(array $objectIds): array
	{
		$counts = array_fill_keys(array_values(array_unique($objectIds)), 0);
		$seen = [];
		foreach ($this->posts as $post) {
			if ($post->kind !== RemotePostKind::Boost
				|| $post->deletedAt !== null
				|| !array_key_exists($post->objectId, $counts)
				|| isset($seen[$post->objectId][$post->actorId])
			) {
				continue;
			}

			$seen[$post->objectId][$post->actorId] = true;
			$counts[$post->objectId]++;
		}

		return $counts;
	}

	private function deleted(RemotePost $post, DateTimeImmutable $deletedAt): RemotePost
	{
		return new RemotePost(
			$post->activityId,
			$post->objectId,
			$post->actorId,
			$post->kind,
			$post->content,
			$post->contentWarning,
			$post->publishedAt,
			$post->objectAuthorId,
			$deletedAt,
			updatedAt: $post->updatedAt,
			objectType: $post->objectType,
			metadata: $post->metadata,
			quotedObjectId: $post->quotedObjectId,
			inReplyToId: $post->inReplyToId,
			audience: $post->audience,
			replyPolicy: $post->replyPolicy,
			hashtags: $post->hashtags,
		);
	}
}
