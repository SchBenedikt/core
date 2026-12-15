<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;

/**
 * Storage of posts and boosts received from remote actors.
 *
 * The activity id is the primary key, so a duplicate delivery cannot create a
 * second timeline row. Deletes are soft: a tombstone keeps the activity id
 * claimed and lets the home timeline filter the object without losing the
 * ability to answer a later duplicate.
 */
interface RemotePostRepository
{
	/**
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the activity id already exists
	 */
	public function insert(RemotePost $post): void;

	/**
	 * Inserts the post or replaces the row sharing its activity id, clearing
	 * a tombstone. Used when a delivered object supersedes a placeholder or
	 * resurrects a row an earlier delivery retired; retransmission control
	 * stays with the caller.
	 */
	public function upsert(RemotePost $post): void;

	/**
	 * Looks up a row including a soft-deleted one, for duplicate detection.
	 */
	public function findByActivityId(string $activityId): ?RemotePost;

	/**
	 * Rows by activity id in one bounded read, soft-deleted included, keyed
	 * by activity id. Unknown ids are simply absent from the result.
	 *
	 * @param list<string> $activityIds
	 *
	 * @return array<string, RemotePost>
	 */
	/**
	 * Every stored remote post (including tombstones and boosts),
	 * oldest first. This is the cutover-export enumeration; the
	 * timeline reads stay the runtime paths.
	 *
	 * @return list<RemotePost>
	 */
	public function allForExport(): array;

	/**
	 * Rows by activity id in one bounded read, soft-deleted included, keyed
	 * by activity id. Unknown ids are simply absent from the result.
	 *
	 * @param list<string> $activityIds
	 *
	 * @return array<string, RemotePost>
	 */
	public function findByActivityIds(array $activityIds): array;

	/**
	 * The live post for an object id; boosts are deliberately excluded.
	 */
	public function findPostByObjectId(string $objectId): ?RemotePost;

	/**
	 * Live posts for several object ids in one bounded read, keyed by object
	 * id. Same row choice as {@see findPostByObjectId()}: boosts and deleted
	 * rows are excluded.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, RemotePost> every requested object id that has a
	 *         live post; unknown ids are simply absent
	 */
	public function findPostsByObjectIds(array $objectIds): array;

	/**
	 * Applies an author's edit to the stored post for an object.
	 *
	 * Only a live `Post` row of that actor is changed; a boost snapshot of the
	 * same object is a different row and keeps what it announced — its content,
	 * warning, type and metadata mirror the original's new revision. The caller
	 * has already checked ownership and ordering.
	 *
	 * `audience` and `objectType` keep their stored values when null; `metadata`
	 * is always replaced, so a revision without typed metadata clears it.
	 *
	 * @return bool whether a row was updated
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
		/**
		 * The hashtag set the revision leaves behind. Null keeps the stored
		 * set — like the audience — while a list, even an empty one, replaces
		 * it, so an edit that drops every tag clears the index.
		 *
		 * @param list<string>|null $hashtags
		 */
		?array $hashtags = null,
	): bool;

	/**
	 * Soft-deletes every live boost of an object, whoever announced it.
	 *
	 * A boost row carries a snapshot of the announced content, so once the
	 * original is gone the wrapper has nothing truthful left to show. This
	 * is not actor-scoped: the delete belongs to the original's author, the
	 * boosts belong to other actors.
	 *
	 * @return int how many boost rows were removed
	 */
	public function softDeleteBoostsByObjectId(
		string $objectId,
		DateTimeImmutable $deletedAt,
	): int;

	/**
	 * Soft-deletes one activity if the actor owns it.
	 *
	 * @return bool whether a live row was removed
	 */
	public function softDeleteByActivityId(
		string $activityId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool;

	/**
	 * Soft-deletes the live post for an object if the actor owns it.
	 *
	 * @return bool whether a live row was removed
	 */
	public function softDeletePostByObjectId(
		string $objectId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool;

	/**
	 * Live posts and boosts by the given actors, newest first.
	 *
	 * `$before` pages backwards and `$after` pages forwards; both accept a
	 * {@see TimelineCursor} so the (published_at, activity id) pair breaks
	 * timestamp ties exactly like the public timelines. The two cursors are
	 * exclusive and may not be combined with each other.
	 *
	 * @param list<string> $actorIds
	 *
	 * @return list<RemotePost>
	 */
	public function timelineForActors(
		array $actorIds,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array;

	/**
	 * Newest live posts published at or after `$since`, for bounded trend scans.
	 *
	 * Only rows that may be enumerated publicly are returned: boosts are
	 * excluded (a boost is engagement on another object, not new content),
	 * deleted rows are excluded, and the stored audience must be `public` —
	 * followers-only, direct and never-verified (`null`) audiences fail
	 * closed. Ordering is `published_at` descending with the activity id as
	 * the deterministic tie-break.
	 *
	 * @return list<RemotePost>
	 */
	public function publicPostsSince(DateTimeImmutable $since, int $limit): array;

	/**
	 * Live public posts for the federated public timeline, newest first.
	 *
	 * Fail-closed like {@see publicPostsSince()}: only `Post` rows whose
	 * stored audience is `public` qualify — followers-only, direct, unlisted
	 * and never-verified (`null`) audiences never appear, deleted rows and
	 * boosts are excluded, and at most one row per object id survives (the
	 * newest live one, matching {@see findPostByObjectId()}). Ordering is
	 * `published_at` descending with the activity id as the deterministic
	 * tie-break, so a {@see TimelineCursor} continues without repeating or
	 * skipping a row. Per-viewer rules (blocks, mutes, moderation, domain
	 * hides) are the caller's job.
	 *
	 * @return list<RemotePost>
	 */
	public function publicTimeline(
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array;

	/**
	 * Live public posts carrying one normalized hashtag, newest first.
	 *
	 * Same corpus rule as {@see publicTimeline()}: the hashtag index only
	 * covers rows that already passed the fail-closed audience check at
	 * write time is NOT assumed — the query re-checks `audience = 'public'`
	 * on every row, so a tag can never surface a restricted post. The tag is
	 * already normalized by the caller. Ordering and cursor semantics match
	 * {@see publicTimeline()}.
	 *
	 * @return list<RemotePost>
	 */
	public function hashtagTimeline(
		string $hashtag,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array;

	/**
	 * Live public posts carrying any of the given normalized hashtags,
	 * newest first. A post with two matching tags appears once.
	 *
	 * Same corpus and cursor rules as {@see hashtagTimeline()}; an empty tag
	 * list is an empty page, not an error.
	 *
	 * @param list<string> $hashtags
	 *
	 * @return list<RemotePost>
	 */
	public function followedHashtagTimeline(
		array $hashtags,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array;

	/**
	 * Replaces the imported-attachment links for one activity.
	 *
	 * Linking is deliberately separate from insert so a post stays available
	 * when one or all of its media imports fail. Passing an empty list removes
	 * existing links. The caller must keep the list within the post attachment
	 * limit.
	 *
	 * The same remote media URL can be attached to several posts, so the
	 * description travels with the link, not the shared attachment row:
	 * `$altTexts` maps an attachment id to the alt text that post advertised
	 * (null when it advertised none). Passing null stores no per-link text at
	 * all, which is what callers that never parsed descriptions use.
	 *
	 * @param list<string> $attachmentIds
	 * @param array<string, ?string>|null $altTexts
	 *
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException
	 */
	public function linkAttachments(string $activityId, array $attachmentIds, ?array $altTexts = null): void;

	/**
	 * @param list<string> $activityIds
	 *
	 * @return array<string, list<string>> attachment ids keyed by activity id,
	 *                                       in stored order
	 */
	public function attachmentIdsFor(array $activityIds): array;

	/**
	 * The per-link alt text of remote attachments.
	 *
	 * Every stored link contributes an entry, including links whose value is
	 * null: the map distinguishes "this post advertised no description" from
	 * "no per-link text was ever recorded". Presenters may still fall back to
	 * the shared attachment row's own alt text for a null value, which is the
	 * wording whichever post supplied when the bytes were first imported.
	 *
	 * @param list<string> $activityIds
	 *
	 * @return array<string, array<string, ?string>> attachment id to alt text,
	 *         keyed by activity id
	 */
	public function attachmentAltTextsFor(array $activityIds): array;

	/**
	 * Replaces the advertised remote-media URL list of one activity.
	 *
	 * The list is what the newest applied revision carried in its attachments
	 * field; a queued media import filters its candidates against it so a job
	 * queued by an older revision cannot re-link media a later edit removed.
	 * An empty list means the revision advertised no usable media URL.
	 *
	 * @param list<string> $mediaUrls
	 */
	public function setMediaUrls(string $activityId, array $mediaUrls): void;

	/**
	 * @param list<string> $activityIds
	 *
	 * @return array<string, list<string>> advertised media URLs keyed by
	 *                                       activity id; activities whose
	 *                                       revision never carried an
	 *                                       attachments field are absent
	 */
	public function mediaUrlsFor(array $activityIds): array;

	/**
	 * Live direct replies known for each remote object id.
	 *
	 * Counts stored remote posts whose in-reply-to reference names the
	 * object; it is an observed lower bound over imported rows, not the
	 * peer's reported total.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, int> every requested object id, zero when unknown
	 */
	public function replyCountsForObjects(array $objectIds): array;

	/**
	 * Live boost rows naming one object, oldest first.
	 *
	 * A remote actor announcing a local post lands here as a boost row keyed
	 * by the announced object id; this is the observed set behind a
	 * rebloggers collection, not a peer-reported total.
	 *
	 * @return list<RemotePost>
	 */
	public function boostsForObject(string $objectId): array;

	/**
	 * Live boost rows naming one object, newest first.
	 *
	 * Same observed set as {@see boostsForObject()}, paged for a
	 * collection: ordered by publication time then actor id so a
	 * {@see TimelineCursor} continues without repeating or skipping an
	 * account. At most one row per actor is returned — a retransmitted
	 * Announce under a fresh activity id is the same member, and only its
	 * newest row survives.
	 *
	 * @return list<RemotePost>
	 */
	public function boostsForObjectPage(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array;

	/**
	 * Live remote posts quoting one object, newest first.
	 *
	 * Boost rows are excluded: a boost of a quote is not itself a quote.
	 * At most one row per quoted post survives, matching
	 * {@see findPostByObjectId()}'s live-row choice. The caller applies
	 * the per-viewer audience rule to every row.
	 *
	 * @return list<RemotePost>
	 */
	public function quotesForObject(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array;

	/**
	 * Live boost rows per object id, counted in one bounded read.
	 *
	 * Same observed set as {@see boostsForObject()}, aggregated for status
	 * projections: a remote actor's Announce of a remote object is stored
	 * engagement the origin never reports back, so the count is a lower
	 * bound over imported rows, not a peer-reported total. A boost is an
	 * account-level action, so rows are counted per distinct actor: a
	 * retransmission under a fresh activity id cannot inflate the total.
	 *
	 * @param list<string> $objectIds
	 *
	 * @return array<string, int> every requested object id, zero when unknown
	 */
	public function boostCountsForObjects(array $objectIds): array;

	/**
	 * The remote posts and boosts that still link this attachment, deleted
	 * rows included so callers can apply their own tombstone rule.
	 *
	 * @return list<RemotePost>
	 */
	public function postsForAttachment(string $attachmentId): array;

	/**
	 * Whether any remote post or boost still links this attachment.
	 *
	 * Cleanup uses this together with the local post link so a shared remote
	 * image is never deleted just because no local post references it.
	 */
	public function isAttachmentLinked(string $attachmentId): bool;
}
