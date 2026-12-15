<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDOException;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

/**
 * Post storage in SQL.
 *
 * Timestamps are stored as fixed-width UTC strings (see {@see Time}), which
 * keeps string comparison chronological on SQLite, PostgreSQL and MySQL
 * alike and makes the timeline query a single indexed range scan.
 */
final class PdoPostRepository implements PostRepository, PostSearchRepository, PostCount
{
	private const COLUMNS = 'id, author_id, content, content_warning, visibility, in_reply_to_id,'
		. ' in_reply_to_remote_object_id, in_reply_to_remote_author,'
		. ' published_at, edited_at, revision, deleted_at, quoted_object_id, quote_state,'
		. ' quote_authorization_id, quote_request_id, archived_at, language,'
		. ' reply_rule, reply_grantees, mention_actor_ids';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function insert(Post $post): void
	{
		try {
			$this->db->transaction(function () use ($post): void {
				$this->db->execute(
					'INSERT INTO ' . PostSchema::TABLE
					. ' (id, author_id, content, content_warning, visibility, in_reply_to_id, in_reply_to_remote_object_id,'
					. ' in_reply_to_remote_author, published_at, edited_at, revision, deleted_at,'
					. ' quoted_object_id, quote_state, quote_authorization_id, quote_request_id, archived_at, language,'
					. ' reply_rule, reply_grantees, mention_actor_ids)'
					. ' VALUES (:id, :author_id, :content, :content_warning, :visibility, :in_reply_to_id,'
					. ' :in_reply_to_remote_object_id, :in_reply_to_remote_author, :published_at, :edited_at, :revision, :deleted_at,'
					. ' :quoted_object_id, :quote_state, :quote_authorization_id, :quote_request_id, :archived_at, :language,'
					. ' :reply_rule, :reply_grantees, :mention_actor_ids)',
					[
						'id' => $post->id,
						'author_id' => $post->authorId,
						'content' => $post->content,
						'content_warning' => $post->contentWarning,
						'visibility' => $post->visibility->value,
						'in_reply_to_id' => $post->inReplyToId,
						'in_reply_to_remote_object_id' => $post->remoteParentObjectId,
						'in_reply_to_remote_author' => $post->remoteParentAuthorId,
						'published_at' => Time::format($post->publishedAt),
						'edited_at' => $post->editedAt === null ? null : Time::format($post->editedAt),
						'revision' => $post->revision,
						'deleted_at' => $post->deletedAt === null ? null : Time::format($post->deletedAt),
						'quoted_object_id' => $post->quotedObjectId,
						'quote_state' => $post->quoteState?->value,
						'quote_authorization_id' => $post->quoteAuthorizationId,
						'quote_request_id' => $post->quoteRequestId,
						'archived_at' => $post->archivedAt === null ? null : Time::format($post->archivedAt),
						'language' => $post->language,
						'reply_rule' => $post->replyRule,
						'reply_grantees' => $post->replyGrantees === [] ? null : json_encode($post->replyGrantees),
						'mention_actor_ids' => $post->mentionActorIds === [] ? null : json_encode($post->mentionActorIds),
					],
				);

				foreach ($post->recipientIds as $position => $recipientId) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::RECIPIENT_TABLE
						. ' (post_id, recipient_id, position) VALUES (:post_id, :recipient_id, :position)',
						[
							'post_id' => $post->id,
							'recipient_id' => $recipientId,
							'position' => $position,
						],
					);
				}

				foreach ($post->attachmentIds as $position => $attachmentId) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::ATTACHMENT_TABLE
						. ' (post_id, attachment_id, position) VALUES (:post_id, :attachment_id, :position)',
						[
							'post_id' => $post->id,
							'attachment_id' => $attachmentId,
							'position' => $position,
						],
					);
				}

				foreach (Hashtags::extract($post->content) as $position => $hashtag) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::HASHTAG_TABLE
						. ' (post_id, hashtag, position) VALUES (:post_id, :hashtag, :position)',
						[
							'post_id' => $post->id,
							'hashtag' => $hashtag,
							'position' => $position,
						],
					);
				}

				foreach (Links::extract($post->content) as $position => $url) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::LINK_TABLE
						. ' (post_id, url, position) VALUES (:post_id, :url, :position)',
						[
							'post_id' => $post->id,
							'url' => $url,
							'position' => $position,
						],
					);
				}

				if ($post->poll !== null) {
					$this->db->execute(
						'INSERT INTO ' . PollSchema::TABLE
						. ' (post_id, multiple, hide_totals, expires_at, votes_count, voters_count)'
						. ' VALUES (:post_id, :multiple, :hide_totals, :expires_at, :votes_count, :voters_count)',
						[
							'post_id' => $post->id,
							'multiple' => $post->poll->multiple ? 1 : 0,
							'hide_totals' => $post->poll->hideTotals ? 1 : 0,
							'expires_at' => Time::format($post->poll->expiresAt),
							'votes_count' => $post->poll->votesCount,
							'voters_count' => $post->poll->votersCount,
						],
					);

					foreach ($post->poll->options as $position => $option) {
						$this->db->execute(
							'INSERT INTO ' . PollSchema::OPTION_TABLE
							. ' (post_id, position, title, votes_count) VALUES (:post_id, :position, :title, :votes_count)',
							[
								'post_id' => $post->id,
								'position' => $position,
								'title' => $option->title,
								'votes_count' => $option->votesCount,
							],
						);
					}
				}
			});
		} catch (PDOException $exception) {
			throw new DatabaseException('The post could not be stored.', 0, $exception);
		}
	}

	public function update(Post $post): void
	{
		try {
			$this->db->transaction(function () use ($post): void {
				$row = $this->db->fetchOne(
					'SELECT deleted_at FROM ' . PostSchema::TABLE . ' WHERE id = :id',
					['id' => $post->id],
				);

				// A tombstone is final: an edit must not revive a deleted post.
				if ($row === null || $row['deleted_at'] !== null) {
					return;
				}

				$this->db->execute(
					'UPDATE ' . PostSchema::TABLE
					. ' SET content = :content, content_warning = :content_warning, visibility = :visibility, language = :language,'
					. ' revision = :revision, edited_at = :edited_at,'
					. ' reply_rule = :reply_rule, reply_grantees = :reply_grantees, mention_actor_ids = :mention_actor_ids'
					. ' WHERE id = :id',
					[
						'id' => $post->id,
						'content' => $post->content,
						'content_warning' => $post->contentWarning,
						'visibility' => $post->visibility->value,
						'language' => $post->language,
						'revision' => $post->revision,
						'edited_at' => $post->editedAt === null ? null : Time::format($post->editedAt),
						'reply_rule' => $post->replyRule,
						'reply_grantees' => $post->replyGrantees === [] ? null : json_encode($post->replyGrantees),
						'mention_actor_ids' => $post->mentionActorIds === [] ? null : json_encode($post->mentionActorIds),
					],
				);

				// The search, tag and media indices have to describe the new
				// content, so the link rows are rebuilt in the same transaction.
				$this->db->execute(
					'DELETE FROM ' . PostSchema::ATTACHMENT_TABLE . ' WHERE post_id = :post_id',
					['post_id' => $post->id],
				);
				foreach ($post->attachmentIds as $position => $attachmentId) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::ATTACHMENT_TABLE
						. ' (post_id, attachment_id, position) VALUES (:post_id, :attachment_id, :position)',
						[
							'post_id' => $post->id,
							'attachment_id' => $attachmentId,
							'position' => $position,
						],
					);
				}

				$this->db->execute(
					'DELETE FROM ' . PostSchema::HASHTAG_TABLE . ' WHERE post_id = :post_id',
					['post_id' => $post->id],
				);
				foreach (Hashtags::extract($post->content) as $position => $hashtag) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::HASHTAG_TABLE
						. ' (post_id, hashtag, position) VALUES (:post_id, :hashtag, :position)',
						[
							'post_id' => $post->id,
							'hashtag' => $hashtag,
							'position' => $position,
						],
					);
				}

				$this->db->execute(
					'DELETE FROM ' . PostSchema::LINK_TABLE . ' WHERE post_id = :post_id',
					['post_id' => $post->id],
				);
				foreach (Links::extract($post->content) as $position => $url) {
					$this->db->execute(
						'INSERT INTO ' . PostSchema::LINK_TABLE
						. ' (post_id, url, position) VALUES (:post_id, :url, :position)',
						[
							'post_id' => $post->id,
							'url' => $url,
							'position' => $position,
						],
					);
				}
			});
		} catch (PDOException $exception) {
			throw new DatabaseException('The post could not be updated.', 0, $exception);
		}
	}

	public function updateQuoteState(string $postId, QuoteState $state, ?string $authorizationId = null): void
	{
		$this->db->execute(
			'UPDATE ' . PostSchema::TABLE
			. ' SET quote_state = :state, quote_authorization_id = :authorization_id'
			. " WHERE id = :id AND deleted_at IS NULL AND quoted_object_id IS NOT NULL"
			. " AND quote_state IN ('pending', 'accepted')",
			[
				'id' => $postId,
				'state' => $state->value,
				'authorization_id' => $authorizationId,
			],
		);
	}

	public function find(string $id): ?Post
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' WHERE id = :id',
			['id' => $id],
		);

		if ($row === null) {
			return null;
		}

		return $this->hydrate(
			$row,
			$this->attachmentIdsFor([$id])[$id] ?? [],
			$this->pollsFor([$id])[$id] ?? null,
			$this->recipientIdsFor([$id])[$id] ?? [],
		);
	}

	public function findMany(array $ids): array
	{
		$unique = [];
		foreach ($ids as $id) {
			if (is_string($id) && $id !== '') {
				$unique[$id] = $id;
			}
		}
		$ids = array_values($unique);

		if ($ids === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($ids as $index => $id) {
			$name = 'id_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $id;
		}

		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);

		$posts = [];
		foreach ($this->hydrateAll($rows) as $post) {
			$posts[$post->id] = $post;
		}

		return $posts;
	}

	public function softDelete(string $id, DateTimeImmutable $deletedAt): void
	{
		$this->db->execute(
			'UPDATE ' . PostSchema::TABLE
			. ' SET deleted_at = :deleted_at WHERE id = :id AND deleted_at IS NULL',
			['id' => $id, 'deleted_at' => Time::format($deletedAt)],
		);
	}

	public function archive(string $id, DateTimeImmutable $archivedAt): void
	{
		$this->db->execute(
			'UPDATE ' . PostSchema::TABLE
			. ' SET archived_at = :archived_at WHERE id = :id AND deleted_at IS NULL AND archived_at IS NULL',
			['id' => $id, 'archived_at' => Time::format($archivedAt)],
		);
	}

	public function unarchive(string $id): void
	{
		$this->db->execute(
			'UPDATE ' . PostSchema::TABLE . ' SET archived_at = NULL WHERE id = :id',
			['id' => $id],
		);
	}

	public function archivedTimeline(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NOT NULL AND author_id = :author';
		$parameters = ['author' => $userId];

		if ($before !== null) {
			if ($beforeId === null) {
				$sql .= ' AND published_at < :before';
			} else {
				$sql .= ' AND (published_at < :before OR (published_at = :before AND id < :before_id))';
				$parameters['before_id'] = $beforeId;
			}
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY published_at DESC, id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function archivedCount(string $userId): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NOT NULL AND author_id = :author',
			['author' => $userId],
		);
	}

	public function publicTimeline(
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
		bool $hideReplies = false,
		?MediaKind $mediaKind = null,
	): array {
		// Unlisted posts are readable by link but never enumerated; only
		// public rows belong in the public timeline.
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL AND visibility = :public';
		$parameters = [
			'public' => Visibility::Public->value,
		];
		if ($hideReplies) {
			$sql .= ' AND in_reply_to_id IS NULL AND in_reply_to_remote_object_id IS NULL';
		}
		if ($mediaKind !== null) {
			$sql .= ' AND EXISTS (SELECT 1 FROM ' . PostSchema::ATTACHMENT_TABLE . ' pa'
				. ' INNER JOIN ' . AttachmentSchema::TABLE . ' a ON a.id = pa.attachment_id'
				. ' WHERE pa.post_id = ' . PostSchema::TABLE . '.id'
				. ' AND a.media_kind = :media_kind)';
			$parameters['media_kind'] = $mediaKind->value;
		}

		if ($before !== null) {
			if ($beforeId === null) {
				$sql .= ' AND published_at < :before';
			} else {
				$sql .= ' AND (published_at < :before OR (published_at = :before AND id < :before_id))';
				$parameters['before_id'] = $beforeId;
			}
			$parameters['before'] = Time::format($before);
		}

		if ($after !== null) {
			if ($afterId === null) {
				$sql .= ' AND published_at > :after';
			} else {
				$sql .= ' AND (published_at > :after OR (published_at = :after AND id > :after_id))';
				$parameters['after_id'] = $afterId;
			}
			$parameters['after'] = Time::format($after);
		}

		$sql .= ' ORDER BY published_at DESC, id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function hashtagTimeline(
		string $hashtag,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' p'
			. ' INNER JOIN ' . PostSchema::HASHTAG_TABLE . ' h ON h.post_id = p.id'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND p.visibility = :public'
			. ' AND h.hashtag = :hashtag';
		$parameters = [
			'public' => Visibility::Public->value,
			'hashtag' => $hashtag,
		];
		if ($hideReplies) {
			$sql .= ' AND p.in_reply_to_id IS NULL AND p.in_reply_to_remote_object_id IS NULL';
		}

		if ($before !== null) {
			if ($beforeId === null) {
				$sql .= ' AND p.published_at < :before';
			} else {
				$sql .= ' AND (p.published_at < :before OR (p.published_at = :before AND p.id < :before_id))';
				$parameters['before_id'] = $beforeId;
			}
			$parameters['before'] = Time::format($before);
		}

		if ($after !== null) {
			if ($afterId === null) {
				$sql .= ' AND p.published_at > :after';
			} else {
				$sql .= ' AND (p.published_at > :after OR (p.published_at = :after AND p.id > :after_id))';
				$parameters['after_id'] = $afterId;
			}
			$parameters['after'] = Time::format($after);
		}

		$sql .= ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function followedHashtagTimeline(
		array $hashtags,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
	): array {
		if ($hashtags === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [
			'public' => Visibility::Public->value,
		];
		foreach (array_values($hashtags) as $index => $hashtag) {
			$name = 'hashtag_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $hashtag;
		}

		$sql = 'SELECT DISTINCT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' p'
			. ' INNER JOIN ' . PostSchema::HASHTAG_TABLE . ' h ON h.post_id = p.id'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND p.visibility = :public'
			. ' AND h.hashtag IN (' . implode(', ', $placeholders) . ')';
		if ($hideReplies) {
			$sql .= ' AND p.in_reply_to_id IS NULL AND p.in_reply_to_remote_object_id IS NULL';
		}

		if ($before !== null) {
			if ($beforeId === null) {
				$sql .= ' AND p.published_at < :before';
			} else {
				$sql .= ' AND (p.published_at < :before OR (p.published_at = :before AND p.id < :before_id))';
				$parameters['before_id'] = $beforeId;
			}
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function relatedHashtags(string $hashtag, int $limit): array
	{
		$rows = $this->db->fetchAll(
			'SELECT h2.hashtag AS hashtag, COUNT(DISTINCT h2.post_id) AS total'
			. ' FROM ' . PostSchema::HASHTAG_TABLE . ' h1'
			. ' INNER JOIN ' . PostSchema::HASHTAG_TABLE . ' h2 ON h2.post_id = h1.post_id'
			. ' INNER JOIN ' . PostSchema::TABLE . ' p ON p.id = h2.post_id'
			. ' WHERE h1.hashtag = :hashtag AND h2.hashtag <> :hashtag'
			. ' AND p.deleted_at IS NULL AND p.archived_at IS NULL AND p.visibility = :public'
			. ' GROUP BY h2.hashtag ORDER BY total DESC, h2.hashtag ASC LIMIT ' . $this->limit($limit),
			[
				'hashtag' => $hashtag,
				'public' => Visibility::Public->value,
			],
		);

		$related = [];
		foreach ($rows as $row) {
			$related[(string) $row['hashtag']] = (int) $row['total'];
		}

		return $related;
	}

	public function authorHashtagCounts(string $userId, int $limit): array
	{
		$rows = $this->db->fetchAll(
			'SELECT h.hashtag AS hashtag, COUNT(DISTINCT p.id) AS uses'
			. ' FROM ' . PostSchema::HASHTAG_TABLE . ' h'
			. ' INNER JOIN ' . PostSchema::TABLE . ' p ON p.id = h.post_id'
			. ' WHERE p.author_id = :user_id AND p.deleted_at IS NULL AND p.archived_at IS NULL'
			. ' AND p.visibility IN (:public, :unlisted)'
			. ' GROUP BY h.hashtag ORDER BY uses DESC, h.hashtag ASC LIMIT ' . $this->limit($limit),
			[
				'user_id' => $userId,
				'public' => Visibility::Public->value,
				'unlisted' => Visibility::Unlisted->value,
			],
		);

		$counts = [];
		foreach ($rows as $row) {
			$counts[(string) $row['hashtag']] = (int) $row['uses'];
		}

		return $counts;
	}

	public function authorHashtagStats(string $userId, array $hashtags): array
	{
		if ($hashtags === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [
			'user_id' => $userId,
			'public' => Visibility::Public->value,
			'unlisted' => Visibility::Unlisted->value,
		];
		foreach (array_values($hashtags) as $index => $hashtag) {
			$name = 'hashtag_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $hashtag;
		}

		$rows = $this->db->fetchAll(
			'SELECT h.hashtag AS hashtag, COUNT(DISTINCT p.id) AS uses, MAX(p.published_at) AS last'
			. ' FROM ' . PostSchema::HASHTAG_TABLE . ' h'
			. ' INNER JOIN ' . PostSchema::TABLE . ' p ON p.id = h.post_id'
			. ' WHERE p.author_id = :user_id AND p.deleted_at IS NULL AND p.archived_at IS NULL'
			. ' AND p.visibility IN (:public, :unlisted)'
			. ' AND h.hashtag IN (' . implode(', ', $placeholders) . ')'
			. ' GROUP BY h.hashtag',
			$parameters,
		);

		$stats = [];
		foreach ($rows as $row) {
			$last = $row['last'];
			$stats[(string) $row['hashtag']] = [
				'uses' => (int) $row['uses'],
				'last' => is_string($last) ? Time::parse($last) : null,
			];
		}

		return $stats;
	}

	public function linkTimeline(
		string $url,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		bool $hideReplies = false,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' p'
			. ' INNER JOIN ' . PostSchema::LINK_TABLE . ' l ON l.post_id = p.id'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND p.visibility = :public'
			. ' AND l.url = :url';
		$parameters = [
			'public' => Visibility::Public->value,
			'url' => $url,
		];
		if ($hideReplies) {
			$sql .= ' AND p.in_reply_to_id IS NULL AND p.in_reply_to_remote_object_id IS NULL';
		}

		if ($before !== null) {
			if ($beforeId === null) {
				$sql .= ' AND p.published_at < :before';
			} else {
				$sql .= ' AND (p.published_at < :before OR (p.published_at = :before AND p.id < :before_id))';
				$parameters['before_id'] = $beforeId;
			}
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function trendingLinks(DateTimeImmutable $since, int $limit, int $offset): array
	{
		$rows = $this->db->fetchAll(
			'SELECT l.url AS url, COUNT(DISTINCT l.post_id) AS shares'
			. ' FROM ' . PostSchema::LINK_TABLE . ' l'
			. ' INNER JOIN ' . PostSchema::TABLE . ' p ON p.id = l.post_id'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND p.visibility = :public'
			. ' AND p.published_at >= :since'
			. ' GROUP BY l.url ORDER BY shares DESC, l.url ASC'
			. ' LIMIT ' . $this->limit($limit) . ' OFFSET ' . $this->offset($offset),
			[
				'public' => Visibility::Public->value,
				'since' => Time::format($since),
			],
		);

		$links = [];
		foreach ($rows as $row) {
			$links[(string) $row['url']] = (int) $row['shares'];
		}

		return $links;
	}

	public function publicPostsSince(DateTimeImmutable $since, int $limit): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' p'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND p.visibility = :public'
			. ' AND p.published_at >= :since'
			. ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, [
			'public' => Visibility::Public->value,
			'since' => Time::format($since),
		]));
	}

	public function authorTimeline(
		string $userId,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforeId = null,
		?DateTimeImmutable $after = null,
		?string $afterId = null,
		bool $includeFollowers = false,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL AND author_id = :author'
			. ' AND visibility IN (:public, :unlisted'
			. ($includeFollowers ? ', :followers' : '') . ')';
		$parameters = [
			'author' => $userId,
			'public' => Visibility::Public->value,
			'unlisted' => Visibility::Unlisted->value,
		];
		if ($includeFollowers) {
			$parameters['followers'] = Visibility::Followers->value;
		}

		if ($before !== null) {
			if ($beforeId === null) {
				$sql .= ' AND published_at < :before';
			} else {
				$sql .= ' AND (published_at < :before OR (published_at = :before AND id < :before_id))';
				$parameters['before_id'] = $beforeId;
			}
			$parameters['before'] = Time::format($before);
		}

		if ($after !== null) {
			if ($afterId === null) {
				$sql .= ' AND published_at > :after';
			} else {
				$sql .= ' AND (published_at > :after OR (published_at = :after AND id > :after_id))';
				$parameters['after_id'] = $afterId;
			}
			$parameters['after'] = Time::format($after);
		}

		$sql .= ' ORDER BY published_at DESC, id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function allPostsByAuthor(string $authorId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE author_id = :author ORDER BY published_at ASC, id ASC',
			['author' => $authorId],
		);

		return $this->hydrateAll($rows);
	}

	/**
	 * @return list<Post>
	 */
	public function authorPosts(string $userId): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL AND author_id = :author'
			. ' AND visibility = :public'
			. ' ORDER BY published_at DESC, id DESC';

		return $this->hydrateAll($this->db->fetchAll($sql, [
			'author' => $userId,
			'public' => Visibility::Public->value,
		]));
	}

	public function authorPostsPage(string $userId, int $limit, int $offset): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL AND author_id = :author'
			. ' AND visibility = :public'
			. ' ORDER BY published_at DESC, id DESC'
			. ' LIMIT ' . $this->limit($limit)
			. ' OFFSET ' . $this->offset($offset);

		return $this->hydrateAll($this->db->fetchAll($sql, [
			'author' => $userId,
			'public' => Visibility::Public->value,
		]));
	}

	public function authorPostCount(string $userId): int
	{
		$value = $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL AND author_id = :author'
			. ' AND visibility = :public',
			[
				'author' => $userId,
				'public' => Visibility::Public->value,
			],
		);

		return (int) $value;
	}

	public function countLive(): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . PostSchema::TABLE . ' WHERE deleted_at IS NULL',
		);
	}

	public function timelineForAuthors(array $authorIds, int $limit, DateTimeImmutable|TimelineCursor|null $before = null, bool $hideReplies = false): array
	{
		if ($authorIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach (array_values($authorIds) as $index => $authorId) {
			$name = 'author_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $authorId;
		}

		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL AND author_id IN (' . implode(', ', $placeholders) . ')'
			. ' AND visibility IN (:public, :unlisted, :followers)';
		if ($hideReplies) {
			$sql .= ' AND in_reply_to_id IS NULL AND in_reply_to_remote_object_id IS NULL';
		}
		$parameters['public'] = Visibility::Public->value;
		$parameters['unlisted'] = Visibility::Unlisted->value;
		$parameters['followers'] = Visibility::Followers->value;

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (published_at < :before_time OR (published_at = :before_equal_time AND id < :before_id))';
			$parameters['before_time'] = Time::format($before->publishedAt);
			$parameters['before_equal_time'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY published_at DESC, id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function repliesTo(string $postId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND in_reply_to_id = :post_id';
		$parameters = ['post_id' => $postId];

		$this->appendKeysetCursor($sql, $parameters, $before);
		$sql .= ' ORDER BY published_at DESC, id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function quotesFor(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND quoted_object_id = :object_id'
			. " AND quote_state = 'accepted'";
		$parameters = ['object_id' => $objectId];

		$this->appendKeysetCursor($sql, $parameters, $before);
		$sql .= ' ORDER BY published_at DESC, id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	/**
	 * Appends the shared (published_at DESC, id DESC) keyset filter used by
	 * every bounded collection page.
	 *
	 * @param array<string, string> $parameters
	 */
	private function appendKeysetCursor(string &$sql, array &$parameters, DateTimeImmutable|TimelineCursor|null $before): void
	{
		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (published_at < :before_time OR (published_at = :before_equal_time AND id < :before_id))';
			$parameters['before_time'] = Time::format($before->publishedAt);
			$parameters['before_equal_time'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND published_at < :before';
			$parameters['before'] = Time::format($before);
		}
	}

	public function replyCount(string $postId): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND in_reply_to_id = :post_id',
			['post_id' => $postId],
		);
	}

	public function replyCountsForPosts(array $postIds): array
	{
		$counts = array_fill_keys(array_values($postIds), 0);
		if ($postIds === []) {
			return $counts;
		}

		$placeholders = [];
		$parameters = [];
		foreach (array_values($postIds) as $index => $postId) {
			$name = 'post_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $postId;
		}

		$rows = $this->db->fetchAll(
			'SELECT in_reply_to_id, COUNT(*) AS total FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND in_reply_to_id IN (' . implode(', ', $placeholders) . ')'
			. ' GROUP BY in_reply_to_id',
			$parameters,
		);

		foreach ($rows as $row) {
			$postId = (string) $row['in_reply_to_id'];
			if (isset($counts[$postId])) {
				$counts[$postId] = (int) $row['total'];
			}
		}

		return $counts;
	}

	public function ownTimeline(string $userId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' p'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL AND (p.author_id = :author'
			. ' OR (p.visibility = :direct AND EXISTS ('
			. ' SELECT 1 FROM ' . PostSchema::RECIPIENT_TABLE . ' r'
			. ' WHERE r.post_id = p.id AND r.recipient_id = :recipient)))';
		$parameters = [
			'author' => $userId,
			'recipient' => $userId,
			'direct' => Visibility::Direct->value,
		];

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (p.published_at < :before OR (p.published_at = :before_equal AND p.id < :before_id))';
			$parameters['before'] = Time::format($before->publishedAt);
			$parameters['before_equal'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND p.published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

		public function directTimelineForUser(
		string $userId,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE . ' p'
			. ' WHERE p.deleted_at IS NULL AND p.archived_at IS NULL'
			. ' AND p.visibility = :direct AND (p.author_id = :author OR EXISTS ('
			. ' SELECT 1 FROM ' . PostSchema::RECIPIENT_TABLE . ' r'
			. ' WHERE r.post_id = p.id AND r.recipient_id = :recipient))';
		$parameters = [
			'direct' => Visibility::Direct->value,
			'author' => $userId,
			'recipient' => $userId,
		];

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (p.published_at < :before_time OR (p.published_at = :before_equal_time AND p.id < :before_id))';
			$parameters['before_time'] = Time::format($before->publishedAt);
			$parameters['before_equal_time'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND p.published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		if ($after instanceof TimelineCursor) {
			$sql .= ' AND (p.published_at > :after_time OR (p.published_at = :after_equal_time AND p.id > :after_id))';
			$parameters['after_time'] = Time::format($after->publishedAt);
			$parameters['after_equal_time'] = Time::format($after->publishedAt);
			$parameters['after_id'] = $after->id;
		} elseif ($after !== null) {
			$sql .= ' AND p.published_at > :after';
			$parameters['after'] = Time::format($after);
		}

		$sql .= ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $this->limit($limit);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	/**
	 * @param list<string>|null $authorIds
	 *
	 * @return list<Post>
	 */
	public function search(
		string $query,
		int $limit,
		int $offset,
		?array $authorIds = null,
	): array {
		$query = trim($query);
		if ($query === '' || $limit < 1 || $authorIds === []) {
			return [];
		}

		$parameters = [
			'public' => Visibility::Public->value,
			'query' => '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query)) . '%',
		];
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . PostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND archived_at IS NULL'
			. ' AND visibility = :public'
			. " AND LOWER(content) LIKE :query ESCAPE '!'";

		if ($authorIds !== null) {
			$placeholders = [];
			foreach (array_values($authorIds) as $index => $authorId) {
				$name = 'author_' . $index;
				$placeholders[] = ':' . $name;
				$parameters[$name] = $authorId;
			}
			$sql .= ' AND author_id IN (' . implode(', ', $placeholders) . ')';
		}

		$sql .= ' ORDER BY published_at DESC, id DESC'
			. ' LIMIT ' . $this->limit($limit)
			. ' OFFSET ' . $this->offset($offset);

		return $this->hydrateAll($this->db->fetchAll($sql, $parameters));
	}

	public function postsForAttachment(string $attachmentId): array
	{
		$sql = 'SELECT p.* FROM ' . PostSchema::TABLE . ' p'
			. ' INNER JOIN ' . PostSchema::ATTACHMENT_TABLE . ' l ON l.post_id = p.id'
			. ' WHERE l.attachment_id = :attachment_id'
			. ' ORDER BY p.published_at DESC, p.id DESC';

		return $this->hydrateAll($this->db->fetchAll($sql, ['attachment_id' => $attachmentId]));
	}

	public function isAttachmentLinked(string $attachmentId): bool
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . PostSchema::ATTACHMENT_TABLE
			. ' WHERE attachment_id = :attachment_id',
			['attachment_id' => $attachmentId],
		) > 0;
	}

	public function attachmentIdsFor(array $postIds): array
	{
		if ($postIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach (array_values($postIds) as $index => $postId) {
			$name = 'post_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $postId;
		}

		$rows = $this->db->fetchAll(
			'SELECT post_id, attachment_id FROM ' . PostSchema::ATTACHMENT_TABLE
			. ' WHERE post_id IN (' . implode(', ', $placeholders) . ')'
			. ' ORDER BY post_id, position',
			$parameters,
		);

		$result = [];
		foreach ($rows as $row) {
			$result[(string) $row['post_id']][] = (string) $row['attachment_id'];
		}

		return $result;
	}

	/**
	 * @param list<string> $postIds
	 *
	 * @return array<string, list<string>>
	 */
	private function recipientIdsFor(array $postIds): array
	{
		if ($postIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach (array_values($postIds) as $index => $postId) {
			$name = 'post_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $postId;
		}

		$rows = $this->db->fetchAll(
			'SELECT post_id, recipient_id FROM ' . PostSchema::RECIPIENT_TABLE
			. ' WHERE post_id IN (' . implode(', ', $placeholders) . ')'
			. ' ORDER BY post_id, position',
			$parameters,
		);

		$result = [];
		foreach ($rows as $row) {
			$result[(string) $row['post_id']][] = (string) $row['recipient_id'];
		}

		return $result;
	}

	/**
	 * Decodes one of the JSON id lists stored next to the post row.
	 *
	 * @return list<string>
	 */
	private static function idList(mixed $value): array
	{
		if (!is_string($value) || $value === '') {
			return [];
		}

		$decoded = json_decode($value, true);
		if (!is_array($decoded)) {
			return [];
		}

		return array_values(array_filter(
			$decoded,
			static fn (mixed $id): bool => is_string($id) && $id !== '',
		));
	}

	/**
	 * Limits are integers the service already clamped; inlining one is what
	 * keeps the statement identical on drivers that refuse a bound LIMIT.
	 */
	private function limit(int $limit): string
	{
		return (string) max(1, $limit);
	}

	/**
	 * Offsets are non-negative integers already clamped by the caller; inlining
	 * one keeps the statement portable across the supported drivers.
	 */
	private function offset(int $offset): string
	{
		return (string) max(0, $offset);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 *
	 * @return list<Post>
	 */
	private function hydrateAll(array $rows): array
	{
		$ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);
		$attachmentIds = $this->attachmentIdsFor($ids);
		$polls = $this->pollsFor($ids);
		$recipients = $this->recipientIdsFor($ids);

		return array_map(
			fn (array $row): Post => $this->hydrate(
				$row,
				$attachmentIds[(string) $row['id']] ?? [],
				$polls[(string) $row['id']] ?? null,
				$recipients[(string) $row['id']] ?? [],
			),
			$rows,
		);
	}

	/**
	 * Polls for a set of posts, in one query for the poll rows and one for
	 * their ordered options instead of a query per timeline entry.
	 *
	 * @param list<string> $postIds
	 *
	 * @return array<string, Poll>
	 */
	private function pollsFor(array $postIds): array
	{
		if ($postIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach (array_values($postIds) as $index => $postId) {
			$name = 'post_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $postId;
		}

		$rows = $this->db->fetchAll(
			'SELECT post_id, multiple, hide_totals, expires_at, votes_count, voters_count FROM '
			. PollSchema::TABLE
			. ' WHERE post_id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);
		if ($rows === []) {
			return [];
		}

		$optionRows = $this->db->fetchAll(
			'SELECT post_id, title, votes_count FROM ' . PollSchema::OPTION_TABLE
			. ' WHERE post_id IN (' . implode(', ', $placeholders) . ')'
			. ' ORDER BY post_id, position',
			$parameters,
		);
		$options = [];
		foreach ($optionRows as $optionRow) {
			$options[(string) $optionRow['post_id']][] = new PollOption(
				(string) $optionRow['title'],
				(int) $optionRow['votes_count'],
			);
		}

		$polls = [];
		foreach ($rows as $row) {
			$postId = (string) $row['post_id'];
			$polls[$postId] = new Poll(
				options: $options[$postId] ?? [],
				multiple: (int) $row['multiple'] === 1,
				hideTotals: (int) $row['hide_totals'] === 1,
				expiresAt: Time::parse((string) $row['expires_at']),
				votesCount: (int) $row['votes_count'],
				votersCount: (int) $row['voters_count'],
			);
		}

		return $polls;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>         $attachmentIds
	 * @param list<string>         $recipientIds
	 */
	private function hydrate(
		array $row,
		array $attachmentIds = [],
		?Poll $poll = null,
		array $recipientIds = [],
	): Post {
		return new Post(
			id: (string) $row['id'],
			authorId: (string) $row['author_id'],
			content: (string) $row['content'],
			visibility: Visibility::from((string) $row['visibility']),
			publishedAt: Time::parse((string) $row['published_at']),
			contentWarning: $row['content_warning'] === null ? null : (string) $row['content_warning'],
			deletedAt: $row['deleted_at'] === null ? null : Time::parse((string) $row['deleted_at']),
			attachmentIds: $attachmentIds,
			poll: $poll,
			recipientIds: $recipientIds,
			inReplyToId: $row['in_reply_to_id'] === null ? null : (string) $row['in_reply_to_id'],
			remoteParentObjectId: ($row['in_reply_to_remote_object_id'] ?? null) === null ? null : (string) $row['in_reply_to_remote_object_id'],
			remoteParentAuthorId: ($row['in_reply_to_remote_author'] ?? null) === null ? null : (string) $row['in_reply_to_remote_author'],
			editedAt: $row['edited_at'] === null ? null : Time::parse((string) $row['edited_at']),
			revision: (int) ($row['revision'] ?? 1),
			quotedObjectId: ($row['quoted_object_id'] ?? null) === null ? null : (string) $row['quoted_object_id'],
			quoteState: ($row['quote_state'] ?? null) === null ? null : QuoteState::from((string) $row['quote_state']),
			quoteAuthorizationId: ($row['quote_authorization_id'] ?? null) === null ? null : (string) $row['quote_authorization_id'],
			quoteRequestId: ($row['quote_request_id'] ?? null) === null ? null : (string) $row['quote_request_id'],
			archivedAt: ($row['archived_at'] ?? null) === null ? null : Time::parse((string) $row['archived_at']),
			language: ($row['language'] ?? null) === null ? null : (string) $row['language'],
			replyRule: ReplyRule::fromStored(($row['reply_rule'] ?? null) === null ? null : (string) $row['reply_rule'])->rule,
			replyGrantees: self::idList($row['reply_grantees'] ?? null),
			mentionActorIds: self::idList($row['mention_actor_ids'] ?? null),
		);
	}
}
