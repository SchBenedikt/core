<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollowSchema;
use AlohaSocial\Core\Domain\Federation\BlockSchema;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\MuteSchema;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function is_string;

/**
 * The combined home timeline in SQL.
 *
 * Local posts, local boosts and remote posts are ordered as one union before
 * the limit is applied. Filtering sources separately and merging them in PHP
 * would let a page contain the wrong number of items at a cursor boundary.
 *
 * Canonical deduplication happens inside the statement, before LIMIT: an
 * entry is suppressed whenever a canonical sibling for the same object is
 * visible anywhere in the reader's timeline, not just inside the fetched
 * window. That is what keeps a boost on page one from reappearing next to its
 * original on page three. The rule mirrors
 * TimelineEntryDeduplicator::canonicalize — a non-boost always outranks a
 * boost, and among entries of the same kind the first in timeline order
 * wins — and the "exists" probes deliberately ignore the cursor so the
 * answer cannot depend on where the page boundary falls.
 *
 * The remote half scopes ActivityPub and AT Protocol follows to the reader,
 * so unfollowing immediately removes the actor's content without deleting
 * shared remote rows. A reader's `social_block` rows are
 * excluded by signing actor and object author, so a block also hides a boost
 * of the blocked actor's content by somebody else.
 */
final class PdoHomeTimelineRepository implements HomeTimelineRepository
{
	public function __construct(
		private readonly Connection $db,
		private readonly ?Clock $clock = null,
	) {
	}

	public function forUser(
		string $localUserId,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
		bool $hideBoosts = false,
		array $visibleLocalAuthorIds = [],
	): array {
		$localCursor = $before === null ? '' : ($before instanceof TimelineCursor
			? ' AND (p.published_at < :local_before OR (p.published_at = :local_before_equal AND p.id < :local_before_id))'
			: ' AND p.published_at < :local_before');
		$boostCursor = $before === null ? '' : ($before instanceof TimelineCursor
			? ' AND (b.created_at < :boost_before OR (b.created_at = :boost_before_equal AND b.id < :boost_before_id))'
			: ' AND b.created_at < :boost_before');
		$remoteCursor = $before === null ? '' : ($before instanceof TimelineCursor
			? ' AND (r.published_at < :remote_before OR (r.published_at = :remote_before_equal AND r.activity_id < :remote_before_id))'
			: ' AND r.published_at < :remote_before');
		$localReplies = $hideReplies
			? ' AND p.in_reply_to_id IS NULL AND p.in_reply_to_remote_object_id IS NULL'
			: '';
		$boostReplies = $hideReplies
			? ' AND p.in_reply_to_id IS NULL AND p.in_reply_to_remote_object_id IS NULL'
			: '';
		$boostRepliesP2 = $hideReplies
			? ' AND p2.in_reply_to_id IS NULL AND p2.in_reply_to_remote_object_id IS NULL'
			: '';
		$remoteReplies = $hideReplies ? ' AND r.in_reply_to_id IS NULL' : '';
		$remoteBoosts = $hideBoosts ? ' AND r.kind <> :boost_kind_hidden' : '';
		$remoteRepliesRd = $hideReplies ? ' AND rd.in_reply_to_id IS NULL' : '';
		$remoteRepliesRo = $hideReplies ? ' AND ro.in_reply_to_id IS NULL' : '';

		// Canonical suppression for the remote half. `rd` is a same-kind
		// sibling that sorts before the row (newer, or same second with a
		// larger activity id); `ro` is a visible non-boost original of the
		// same object. Both probes reuse the full visibility predicate of the
		// remote branch — follow scope, blocks, mutes and exclusive lists —
		// but never the cursor, so the verdict is page independent.
		$remoteCanonical = ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . RemotePostSchema::TABLE . ' rd'
			. ' WHERE rd.object_id = r.object_id AND rd.kind = r.kind AND rd.deleted_at IS NULL'
			. self::remoteEligibility('rd', 'remote_user', 'atproto_user', 'block_user', 'remote_mute_user', 'remote_mute_now', 'list_user')
			. $remoteRepliesRd
			. ' AND (rd.published_at > r.published_at'
			. ' OR (rd.published_at = r.published_at AND rd.activity_id > r.activity_id))'
			. ')'
			. ' AND (r.kind <> :boost_kind_canonical OR NOT EXISTS ('
			. ' SELECT 1 FROM ' . RemotePostSchema::TABLE . ' ro'
			. ' WHERE ro.object_id = r.object_id AND ro.kind = :post_kind AND ro.deleted_at IS NULL'
			. self::remoteEligibility('ro', 'remote_user', 'atproto_user', 'block_user', 'remote_mute_user', 'remote_mute_now', 'list_user')
			. $remoteRepliesRo
			. '))';

		// Canonical suppression for local boosts. The boosted post's own
		// entry is guaranteed to be in this reader's timeline when the author
		// is the reader or one of the followed local authors the decorator
		// merges in, so those boosts never render. A newer boost of the same
		// post by the same reader outranks an older one everywhere, not just
		// inside one fetched window.
		$followedAuthors = array_values(array_unique(array_filter(
			$visibleLocalAuthorIds,
			static fn (string $authorId): bool => $authorId !== '',
		)));
		$followedClause = '';
		$followedParams = [];
		if ($followedAuthors !== []) {
			$placeholders = [];
			foreach ($followedAuthors as $index => $authorId) {
				$placeholders[] = ':boost_followed_' . $index;
				$followedParams['boost_followed_' . $index] = $authorId;
			}
			$followedClause = ' AND p.author_id NOT IN (' . implode(', ', $placeholders) . ')';
		}
		$localBoostCanonical = ' AND p.author_id <> :boost_self_user' . $followedClause
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . BoostSchema::TABLE . ' b2'
			. ' JOIN ' . PostSchema::TABLE . ' p2 ON p2.id = b2.post_id'
			. ' WHERE b2.post_id = b.post_id AND b2.user_id = b.user_id'
			. ' AND (b2.created_at > b.created_at'
			. ' OR (b2.created_at = b.created_at AND b2.id > b.id))'
			. ' AND p2.deleted_at IS NULL AND p2.archived_at IS NULL'
			. " AND p2.visibility IN ('public', 'unlisted')"
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . BlockSchema::TABLE . ' bb2'
			. ' WHERE bb2.local_user_id = :boost_block_user AND bb2.actor_id = p2.author_id'
			. ')'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . MuteSchema::TABLE . ' bm2'
			. ' WHERE bm2.user_id = :boost_mute_user AND bm2.actor_id = p2.author_id'
			. ' AND (bm2.expires_at IS NULL OR bm2.expires_at > :boost_mute_now)'
			. ')' . $boostRepliesP2 . ')';

		$localBoosts = $hideBoosts ? '' : ' UNION ALL'
			. ' SELECT b.id AS item_id, b.user_id AS author_id, p.id AS object_id, p.author_id AS object_author_id,'
			. ' p.content AS content, p.content_warning AS content_warning, b.created_at AS published_at,'
			. ' p.visibility AS visibility, b.user_id AS boosted_by,'
			. ' COALESCE(p.in_reply_to_id, p.in_reply_to_remote_object_id) AS in_reply_to_id,'
			. ' p.language AS language, \'local\' AS source, NULL AS object_metadata'
			. ' FROM ' . BoostSchema::TABLE . ' b JOIN ' . PostSchema::TABLE . ' p ON p.id = b.post_id'
			. ' WHERE b.user_id = :boost_user AND p.deleted_at IS NULL AND p.archived_at IS NULL'
			. " AND p.visibility IN ('public', 'unlisted')"
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . BlockSchema::TABLE . ' bb'
			. ' WHERE bb.local_user_id = :boost_block_user AND bb.actor_id = p.author_id'
			. ')'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . MuteSchema::TABLE . ' bm'
			. ' WHERE bm.user_id = :boost_mute_user AND bm.actor_id = p.author_id'
			. ' AND (bm.expires_at IS NULL OR bm.expires_at > :boost_mute_now)'
			. ')' . $boostReplies . $localBoostCanonical . $boostCursor;

		$sql = 'SELECT item_id, author_id, object_id, object_author_id, content,'
			. ' content_warning, published_at, visibility, boosted_by, in_reply_to_id,'
			. ' language, source, object_metadata'
			. ' FROM ('
			. ' SELECT p.id AS item_id, p.author_id AS author_id, p.id AS object_id,'
			. ' p.author_id AS object_author_id, p.content AS content,'
			. ' p.content_warning AS content_warning, p.published_at AS published_at,'
			. ' p.visibility AS visibility, NULL AS boosted_by,'
			. ' COALESCE(p.in_reply_to_id, p.in_reply_to_remote_object_id) AS in_reply_to_id,'
			. ' p.language AS language, \'local\' AS source, NULL AS object_metadata'
			. ' FROM ' . PostSchema::TABLE . ' p'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND (p.author_id = :local_user'
			. ' OR (p.visibility = :local_direct AND EXISTS ('
			. ' SELECT 1 FROM ' . PostSchema::RECIPIENT_TABLE . ' pr'
			. ' WHERE pr.post_id = p.id AND pr.recipient_id = :local_recipient)))'
			. $localReplies
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . MuteSchema::TABLE . ' pm'
			. ' WHERE pm.user_id = :local_mute_user AND pm.actor_id = p.author_id'
			. ' AND (pm.expires_at IS NULL OR pm.expires_at > :local_mute_now)'
			. ')' . $localCursor
			. $localBoosts
			. ' UNION ALL'
			. ' SELECT r.activity_id AS item_id, r.actor_id AS author_id, r.object_id AS object_id,'
			. ' r.object_author_id AS object_author_id, r.content AS content,'
			. ' r.content_warning AS content_warning, r.published_at AS published_at,'
			. ' NULL AS visibility,'
			. ' CASE WHEN r.kind = :boost_kind THEN r.actor_id ELSE NULL END AS boosted_by,'
			. ' r.in_reply_to_id AS in_reply_to_id,'
			. ' NULL AS language, \'remote\' AS source, r.object_metadata AS object_metadata'
			. ' FROM ' . RemotePostSchema::TABLE . ' r'
			. ' WHERE ('
			. ' EXISTS (SELECT 1 FROM ' . FollowingSchema::TABLE . ' f'
			. " WHERE f.actor_id = r.actor_id AND f.local_user_id = :remote_user AND f.state = 'accepted')"
			. ' OR EXISTS (SELECT 1 FROM ' . AtprotoFollowSchema::TABLE . ' af'
			. " WHERE af.subject_did = r.actor_id AND af.local_user_id = :atproto_user AND af.state = 'active')"
			. ')'
			. ' AND r.deleted_at IS NULL'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . BlockSchema::TABLE . ' b'
			. ' WHERE b.local_user_id = :block_user'
			. ' AND (b.actor_id = r.actor_id OR b.actor_id = r.object_author_id)'
			. ')'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . MuteSchema::TABLE . ' rm'
			. ' WHERE rm.user_id = :remote_mute_user'
			. ' AND (rm.actor_id = r.actor_id OR rm.actor_id = r.object_author_id)'
			. ' AND (rm.expires_at IS NULL OR rm.expires_at > :remote_mute_now)'
			. ')'
			// Exclusive lists hide their remote members from the owner's home
			// timeline too, matching the local-member rule in
			// LocalFollowHomeTimelineRepository: membership on the signing
			// actor or the object author both suppress the row.
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . AccountListSchema::MEMBER_TABLE . ' lm'
			. ' INNER JOIN ' . AccountListSchema::TABLE . ' ls ON ls.id = lm.list_id'
			. ' WHERE ls.user_id = :list_user AND ls.exclusive = 1'
			. ' AND (lm.account_id = r.actor_id OR lm.account_id = r.object_author_id)'
			. ')' . $remoteReplies . $remoteBoosts . $remoteCanonical . $remoteCursor
			. ') timeline'
			. ' ORDER BY published_at DESC, item_id DESC'
			. ' LIMIT ' . max(1, $limit);

		$muteNow = Time::format(($this->clock ?? new SystemClock())->now());
		$parameters = [
			'local_user' => $localUserId,
			'local_recipient' => $localUserId,
			'local_direct' => Visibility::Direct->value,
			'local_mute_user' => $localUserId,
			'remote_user' => $localUserId,
			'atproto_user' => $localUserId,
			'remote_mute_user' => $localUserId,
			'block_user' => $localUserId,
			'list_user' => $localUserId,
			'boost_kind' => RemotePostKind::Boost->value,
			'post_kind' => RemotePostKind::Post->value,
			'boost_kind_canonical' => RemotePostKind::Boost->value,
			'local_mute_now' => $muteNow,
			'remote_mute_now' => $muteNow,
		];

		// PDO rejects parameters that are bound but absent from the statement,
		// so the boost-only placeholders are added only when the UNION emits them.
		if (!$hideBoosts) {
			$parameters['boost_user'] = $localUserId;
			$parameters['boost_self_user'] = $localUserId;
			$parameters['boost_block_user'] = $localUserId;
			$parameters['boost_mute_user'] = $localUserId;
			$parameters['boost_mute_now'] = $muteNow;
			$parameters += $followedParams;
		} else {
			$parameters['boost_kind_hidden'] = RemotePostKind::Boost->value;
		}

		if ($before !== null) {
			$time = $before instanceof TimelineCursor ? $before->publishedAt : $before;
			$parameters['local_before'] = Time::format($time);
			$parameters['remote_before'] = Time::format($time);
			if (!$hideBoosts) {
				$parameters['boost_before'] = Time::format($time);
			}
			if ($before instanceof TimelineCursor) {
				$parameters['local_before_equal'] = Time::format($time);
				$parameters['remote_before_equal'] = Time::format($time);
				$parameters['local_before_id'] = $before->id;
				$parameters['remote_before_id'] = $before->id;
				if (!$hideBoosts) {
					$parameters['boost_before_equal'] = Time::format($time);
					$parameters['boost_before_id'] = $before->id;
				}
			}
		}

		$rows = $this->db->fetchAll($sql, $parameters);

		return TimelineEntryDeduplicator::deduplicateBoosts(
			array_map(fn (array $row): TimelineEntry => $this->hydrate($row), $rows),
		);
	}

	/**
	 * The visibility predicate every remote-timeline row must satisfy,
	 * parameterized so canonical-dedup probes can reuse it for sibling rows.
	 *
	 * The probes deliberately contain no cursor clause: whether a canonical
	 * sibling exists is a property of the whole timeline, not of the window
	 * currently being fetched.
	 */
	private static function remoteEligibility(
		string $alias,
		string $followParam,
		string $atprotoParam,
		string $blockParam,
		string $muteParam,
		string $muteNowParam,
		string $listParam,
	): string {
		return ' AND ('
			. ' EXISTS (SELECT 1 FROM ' . FollowingSchema::TABLE . ' f'
			. " WHERE f.actor_id = {$alias}.actor_id AND f.local_user_id = :{$followParam} AND f.state = 'accepted')"
			. ' OR EXISTS (SELECT 1 FROM ' . AtprotoFollowSchema::TABLE . ' af'
			. " WHERE af.subject_did = {$alias}.actor_id AND af.local_user_id = :{$atprotoParam} AND af.state = 'active')"
			. ')'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . BlockSchema::TABLE . ' b'
			. " WHERE b.local_user_id = :{$blockParam}"
			. " AND (b.actor_id = {$alias}.actor_id OR b.actor_id = {$alias}.object_author_id)"
			. ')'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . MuteSchema::TABLE . ' rm'
			. " WHERE rm.user_id = :{$muteParam}"
			. " AND (rm.actor_id = {$alias}.actor_id OR rm.actor_id = {$alias}.object_author_id)"
			. " AND (rm.expires_at IS NULL OR rm.expires_at > :{$muteNowParam})"
			. ')'
			. ' AND NOT EXISTS ('
			. ' SELECT 1 FROM ' . AccountListSchema::MEMBER_TABLE . ' lm'
			. ' INNER JOIN ' . AccountListSchema::TABLE . ' ls ON ls.id = lm.list_id'
			. " WHERE ls.user_id = :{$listParam} AND ls.exclusive = 1"
			. " AND (lm.account_id = {$alias}.actor_id OR lm.account_id = {$alias}.object_author_id)"
			. ')';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): TimelineEntry
	{
		return new TimelineEntry(
			id: (string) $row['item_id'],
			authorId: (string) $row['author_id'],
			objectId: (string) $row['object_id'],
			objectAuthorId: $row['object_author_id'] === null ? null : (string) $row['object_author_id'],
			content: (string) $row['content'],
			contentWarning: $row['content_warning'] === null ? null : (string) $row['content_warning'],
			publishedAt: Time::parse((string) $row['published_at']),
			visibility: $row['visibility'] === null ? null : Visibility::from((string) $row['visibility']),
			boostedBy: $row['boosted_by'] === null ? null : (string) $row['boosted_by'],
			inReplyToId: $row['in_reply_to_id'] === null ? null : (string) $row['in_reply_to_id'],
			source: (string) $row['source'],
			language: $this->entryLanguage($row),
		);
	}

	/**
	 * The language a reader-side filter can trust: the local column when the
	 * row carries one, otherwise the tag proven at ingest inside the remote
	 * object's stored metadata. Anything unreadable stays null, which a
	 * language filter treats as unmatched rather than guessing.
	 *
	 * @param array<string, mixed> $row
	 */
	private function entryLanguage(array $row): ?string
	{
		if (is_string($row['language'] ?? null) && $row['language'] !== '') {
			return $row['language'];
		}

		$metadata = $row['object_metadata'] ?? null;
		if (!is_string($metadata) || $metadata === '') {
			return null;
		}

		return RemoteObjectMetadata::fromStored($metadata)?->language;
	}
}
