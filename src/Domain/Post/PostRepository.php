<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use AlohaSocial\Core\Domain\Media\MediaKind;
use DateTimeImmutable;

/**
 * Storage of posts.
 *
 * Timelines are newest first, with the post id as the tie-breaker, so paging
 * is stable even when two posts share a second. `$before` is exclusive.
 */
interface PostRepository
{
	/**
	 * Inserts a new post.
	 *
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the id is taken
	 */
	public function insert(Post $post): void;

	/**
	 * Replaces the editable fields of a live post.
	 *
	 * Content, warning, visibility, revision and `edited_at` are written and
	 * the attachment and hashtag links are rebuilt, so the indices agree with
	 * the new content. The row keeps its id, author, publication time and
	 * recipients. A deleted post is not revived and an unknown id is a no-op;
	 * the caller has already loaded and authorised the post.
	 */
	public function update(Post $post): void;

	public function find(string $id): ?Post;

	/**
	 * Posts by id in one bounded read, live and deleted alike, keyed by id.
	 * Unknown ids are simply absent from the result.
	 *
	 * @param list<string> $ids
	 *
	 * @return array<string, Post>
	 */
	public function findMany(array $ids): array;

	/**
	 * Applies the answer to an outgoing quote to the stored post.
	 *
	 * The quote target itself and the request id stay; only the state and, for
	 * an acceptance, the authorization id change. Rejected and revoked stay
	 * final, so a late Accept cannot revive a withdrawn grant.
	 */
	public function updateQuoteState(string $postId, QuoteState $state, ?string $authorizationId = null): void;

	/**
	 * Marks a post as deleted. Deleting an unknown id is a no-op.
	 */
	public function softDelete(string $id, DateTimeImmutable $deletedAt): void;

	/**
	 * Marks a live post archived without changing its publication or
	 * federation state. Unknown and deleted ids are a no-op.
	 */
	public function archive(string $id, DateTimeImmutable $archivedAt): void;

	/** Reverses {@see archive()}; unknown rows are a no-op. */
	public function unarchive(string $id): void;

	/**
	 * Archived live posts of one author, newest first. Owner-only by contract;
	 * the caller has already checked the account.
	 *
	 * @return list<Post>
	 */
	public function archivedTimeline(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
	): array;

	public function archivedCount(string $userId): int;

	/**
	 * Everything the public timelines may show.
	 *
	 * Archived posts are omitted from discovery even though their detail
	 * route stays addressable. Only `public` posts: unlisted is dereferenceable but must not be
	 * enumerated, so it never appears here. `$mediaKind` keeps only posts
	 * carrying at least one attachment of that kind.
	 *
	 * @return list<Post>
	 */
	public function publicTimeline(
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
		bool $hideReplies = false,
		?MediaKind $mediaKind = null,
	): array;

	/**
	 * Public posts carrying exactly one hashtag, newest first.
	 *
	 * The tag is already normalized by the caller. Unlisted, followers-only
	 * and direct posts are never returned: a tag timeline is a discoverable
	 * public surface, and listing an unlisted post there would undo its
	 * omission from discovery.
	 *
	 * @return list<Post>
	 */
	public function hashtagTimeline(
		string $hashtag,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
	): array;

	/**
	 * Public posts carrying any of the supplied normalized tags, newest first,
	 * with the same id-aware cursor as the single-tag timeline. A post with
	 * two followed tags appears once. Unlisted, followers-only and direct
	 * posts are never returned: following a tag does not make an unlisted post
	 * discoverable.
	 *
	 * @param list<string> $hashtags
	 *
	 * @return list<Post>
	 */
	public function followedHashtagTimeline(
		array $hashtags,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
	): array;

	/**
	 * Hashtags co-occurring with one tag on publicly listable posts, most
	 * shared first with the hashtag ascending on a tie.
	 *
	 * The corpus rule matches {@see hashtagTimeline()}: only live public
	 * posts count, so related tags can never surface an unlisted,
	 * followers-only or direct post. The requested tag is never a result.
	 *
	 * @param string $hashtag already normalized by the caller
	 *
	 * @return array<string, int> hashtag => number of distinct posts, ordered
	 */
	public function relatedHashtags(string $hashtag, int $limit): array;

	/**
	 * Hashtag usage across one author's live public and unlisted posts,
	 * most used first with the hashtag ascending on a tie.
	 *
	 * A post contributes once per hashtag, so the count is "how many of the
	 * author's posts carry the tag". Unlisted posts count because their
	 * author chose to publish them; followers-only and direct posts never
	 * do, matching the profile surfaces that read this.
	 *
	 * @return array<string, int> hashtag => number of distinct posts, ordered
	 */
	public function authorHashtagCounts(string $userId, int $limit): array;

	/**
	 * Per-tag post counts and newest post time for one author's live public
	 * and unlisted posts, restricted to the supplied normalized tags.
	 *
	 * The corpus rule matches {@see authorHashtagCounts()}. Tags the author
	 * never used are absent from the result rather than reported as zero.
	 *
	 * @param list<string> $hashtags normalized by the caller
	 *
	 * @return array<string, array{uses: int, last: ?DateTimeImmutable}> keyed by hashtag
	 */
	public function authorHashtagStats(string $userId, array $hashtags): array;

	/**
	 * Public posts carrying one normalized link, newest first.
	 *
	 * The URL is already normalized by the caller ({@see Links::normalize()}),
	 * so the match is exact: two spellings of the same page are two links.
	 * The corpus rule matches {@see hashtagTimeline()}: unlisted,
	 * followers-only and direct posts are never returned.
	 *
	 * @return list<Post>
	 */
	public function linkTimeline(
		string $url,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
	): array;

	/**
	 * Links most attached to live public posts published at or after `$since`,
	 * most shared first with the URL ascending on a tie.
	 *
	 * Each post contributes at most one share per link, so the count is "how
	 * many posts link here", not how many times the URL was typed.
	 *
	 * @return array<string, int> url => number of distinct posts, ordered
	 */
	public function trendingLinks(DateTimeImmutable $since, int $limit, int $offset): array;

	/**
	 * Newest live public posts published at or after `$since`.
	 *
	 * A bounded scan for aggregation reads (federated trends): the same corpus
	 * rule as {@see publicTimeline()} — unlisted, followers-only, direct,
	 * archived and deleted posts never appear — restricted to a recent window
	 * and capped by `$limit`. Ordering is `published_at` descending with the
	 * post id as the deterministic tie-break.
	 *
	 * @return list<Post>
	 */
	public function publicPostsSince(DateTimeImmutable $since, int $limit): array;

	/**
	 * Live posts of one author, with the same id-aware cursor as
	 * {@see publicTimeline()}.
	 *
	 * Public and unlisted posts are always included. `$includeFollowers` adds
	 * followers-only posts for a caller that has already established the author
	 * or accepted-follower relationship; direct posts are never included.
	 *
	 * @return list<Post>
	 */
	public function authorTimeline(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
		bool $includeFollowers = false,
	): array;

	/**
	 * Every `public` post of one author, newest first, for the outbox.
	 *
	 * The outbox is an enumerable public endpoint, so neither a followers-only
	 * post nor an unlisted one belongs in it: a follower-only row would leak
	 * and an unlisted row would defeat its omission from discovery. The note
	 * URL of an unlisted post stays fetchable.
	 *
	 * @return list<Post>
	 */
	/**
	 * Every post of one author (including deleted, archived and
	 * non-public ones), oldest first. This is the cutover-export
	 * enumeration; authorPosts() stays the public timeline read.
	 *
	 * @return list<Post>
	 */
	public function allPostsByAuthor(string $authorId): array;

	/**
	 * The public-author collection: live, non-archived, publicly
	 * listable posts only, newest first.
	 *
	 * @return list<Post>
	 */
	public function authorPosts(string $userId): array;

	/**
	 * One page of the same public-author collection, newest first.
	 *
	 * @return list<Post>
	 */
	public function authorPostsPage(string $userId, int $limit, int $offset): array;

	/**
	 * The number of rows {@see authorPostsPage()} pages over.
	 */
	public function authorPostCount(string $userId): int;

	/**
	 * Every live post of one local user, including non-public ones, plus
	 * direct posts addressed to that user.
	 *
	 * The combined home timeline uses this for the reader's own posts and
	 * direct messages; the remote half comes from
	 * {@see \AlohaSocial\Core\Domain\Federation\RemotePostRepository}.
	 *
	 * @return list<Post>
	 */
	public function ownTimeline(string $userId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array;

	/**
	 * Direct posts sent by or addressed to one local account, newest first.
	 * Only live, non-archived direct posts are returned.
	 *
	 * @return list<Post>
	 */
	public function directTimelineForUser(string $userId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null, DateTimeImmutable|TimelineCursor|null $after = null): array;

	/**
	 * Live posts of several local authors, newest first.
	 *
	 * Used by the home timeline for local accounts the reader follows. Public,
	 * unlisted and followers-only posts are included; direct posts are excluded
	 * because their recipients are explicit and are not modelled here.
	 *
	 * @param list<string> $authorIds
	 *
	 * @return list<Post>
	 */
	public function timelineForAuthors(array $authorIds, int $limit, DateTimeImmutable|TimelineCursor|null $before = null, bool $hideReplies = false): array;

	/**
	 * Live direct replies to one post, newest first.
	 *
	 * Visibility is not filtered here: the caller has a viewer context and
	 * must apply the same check as the detail route before returning a row.
	 *
	 * @return list<Post>
	 */
	public function repliesTo(string $postId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array;

	/**
	 * Live local posts quoting one object, newest first.
	 *
	 * Only accepted quotes are listed: a pending, rejected or revoked
	 * quote does not publish its target link. Visibility is not filtered
	 * here — the caller applies the same per-viewer check as the detail
	 * route before returning a row.
	 *
	 * @return list<Post>
	 */
	public function quotesFor(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array;

	/**
	 * Number of live direct replies to one post.
	 */
	public function replyCount(string $postId): int;

	/**
	 * @param list<string> $postIds
	 *
	 * @return array<string, int> every requested id, with zero for no replies
	 */
	public function replyCountsForPosts(array $postIds): array;

	/**
	 * Attachment ids for a set of posts, in their stored order.
	 *
	 * The home timeline's local entries carry a post id but not the full post;
	 * the presenter uses this one query instead of loading each post again.
	 *
	 * @param list<string> $postIds
	 *
	 * @return array<string, list<string>> keyed by post id
	 */
	public function attachmentIdsFor(array $postIds): array;

	/**
	 * Whether any post link still references the attachment.
	 *
	 * Soft-deleted posts count: their link row survives the tombstone, so
	 * deleting the metadata would leave a dangling reference. A host cleanup
	 * may remove such links after the post is gone.
	 */
	/**
	 * Every post linking an attachment, newest first.
	 *
	 * Deleted posts are included: their link rows survive the tombstone, and a
	 * reader has to be able to tell "no post publishes this" from "only a
	 * deleted post used to". The first attaching author is the only one who
	 * may link it, so the returned posts always share an author.
	 *
	 * @return list<Post>
	 */
	public function postsForAttachment(string $attachmentId): array;

	public function isAttachmentLinked(string $attachmentId): bool;
}
