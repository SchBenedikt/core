<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

use const JSON_THROW_ON_ERROR;

/**
 * Remote-post storage in SQL.
 *
 * The primary key is the activity id, so replay protection survives a process
 * restart even when the activity log's retention window has passed. Timestamps
 * use the canonical fixed-width form and are ordered as text.
 */
final class PdoRemotePostRepository implements RemotePostRepository, RemoteDomainCount
{
	public const MAX_ATTACHMENTS = 10;

	private const COLUMNS = 'activity_id, object_id, object_author_id, actor_id, kind,'
		. ' object_type, object_metadata, quoted_object_id, in_reply_to_id, audience, content, content_warning,'
		. ' published_at, updated_at, deleted_at, reply_policy, hashtags';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function insert(RemotePost $post): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . RemotePostSchema::TABLE
				. ' (' . self::COLUMNS . ')'
				. ' VALUES (:activity_id, :object_id, :object_author_id, :actor_id, :kind,'
				. ' :object_type, :object_metadata, :quoted_object_id, :in_reply_to_id, :audience, :content, :content_warning,'
				. ' :published_at, :updated_at, :deleted_at, :reply_policy, :hashtags)',
				$this->parameters($post),
			);
			$this->writeHashtags($post->activityId, $post->hashtags);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The remote post could not be stored.', 0, $exception);
		}
	}

	public function upsert(RemotePost $post): void
	{
		$parameters = $this->parameters($post);

		if ($this->findByActivityId($post->activityId) !== null) {
			$this->update($post->activityId, $parameters);
			$this->writeHashtags($post->activityId, $post->hashtags);

			return;
		}

		try {
			$this->insert($post);
		} catch (DatabaseException) {
			// A concurrent request may have inserted the same activity id
			// between the lookup and this insert; refresh that row instead.
			if ($this->findByActivityId($post->activityId) === null) {
				throw new DatabaseException('The remote post could not be stored.');
			}

			$this->update($post->activityId, $parameters);
			$this->writeHashtags($post->activityId, $post->hashtags);
		}
	}

	/**
	 * @return array<string, string|int|null>
	 */
	private function parameters(RemotePost $post): array
	{
		return [
			'activity_id' => $post->activityId,
			'object_id' => $post->objectId,
			'object_author_id' => $post->objectAuthorId,
			'actor_id' => $post->actorId,
			'kind' => $post->kind->value,
			'object_type' => $post->objectType->value,
			'object_metadata' => $post->metadata?->toJson(),
			'quoted_object_id' => $post->quotedObjectId,
			'in_reply_to_id' => $post->inReplyToId,
			'audience' => $post->audience?->value,
			'content' => $post->content,
			'content_warning' => $post->contentWarning,
			'published_at' => Time::format($post->publishedAt),
			'updated_at' => $post->updatedAt === null ? null : Time::format($post->updatedAt),
			'deleted_at' => $post->deletedAt === null ? null : Time::format($post->deletedAt),
			'reply_policy' => $post->replyPolicy?->toJson(),
			'hashtags' => $this->hashtagsJson($post->hashtags),
		];
	}

	/**
	 * @param array<string, string|int|null> $parameters
	 */
	private function update(string $activityId, array $parameters): void
	{
		$this->db->execute(
			'UPDATE ' . RemotePostSchema::TABLE
			. ' SET object_id = :object_id, object_author_id = :object_author_id,'
			. ' actor_id = :actor_id, kind = :kind, object_type = :object_type,'
			. ' object_metadata = :object_metadata, quoted_object_id = :quoted_object_id,'
			. ' in_reply_to_id = :in_reply_to_id, audience = :audience, content = :content,'
			. ' content_warning = :content_warning, published_at = :published_at,'
			. ' updated_at = :updated_at, deleted_at = :deleted_at, reply_policy = :reply_policy,'
			. ' hashtags = :hashtags'
			. ' WHERE activity_id = :activity_id',
			['activity_id' => $activityId, ...$parameters],
		);
	}

	public function findByActivityId(string $activityId): ?RemotePost
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
			. ' WHERE activity_id = :activity_id',
			['activity_id' => $activityId],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function allForExport(): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE . ' ORDER BY published_at ASC, activity_id ASC',
		);

		return array_map($this->hydrate(...), $rows);
	}

	public function findByActivityIds(array $activityIds): array
	{
		$unique = [];
		foreach ($activityIds as $activityId) {
			if (is_string($activityId) && $activityId !== '') {
				$unique[$activityId] = $activityId;
			}
		}
		$activityIds = array_values($unique);

		if ($activityIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($activityIds as $index => $activityId) {
			$name = 'activity_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $activityId;
		}

		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
			. ' WHERE activity_id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);

		$posts = [];
		foreach ($rows as $row) {
			$post = $this->hydrate($row);
			$posts[$post->activityId] = $post;
		}

		return $posts;
	}

	public function findPostByObjectId(string $objectId): ?RemotePost
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
			. ' WHERE object_id = :object_id AND kind = :kind AND deleted_at IS NULL'
			. ' ORDER BY published_at DESC, activity_id DESC LIMIT 1',
			['object_id' => $objectId, 'kind' => RemotePostKind::Post->value],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function findPostsByObjectIds(array $objectIds): array
	{
		$unique = [];
		foreach ($objectIds as $objectId) {
			if (is_string($objectId) && $objectId !== '') {
				$unique[$objectId] = $objectId;
			}
		}
		$objectIds = array_values($unique);

		if ($objectIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = ['kind' => RemotePostKind::Post->value];
		foreach ($objectIds as $index => $objectId) {
			$name = 'object_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $objectId;
		}

		// Same ordering as findPostByObjectId: the newest row of an object id
		// wins, so the first hydrated row per object id is the answer.
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
			. ' WHERE object_id IN (' . implode(', ', $placeholders) . ')'
			. ' AND kind = :kind AND deleted_at IS NULL'
			. ' ORDER BY published_at DESC, activity_id DESC',
			$parameters,
		);

		$posts = [];
		foreach ($rows as $row) {
			$post = $this->hydrate($row);
			$posts[$post->objectId] ??= $post;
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
		$updated = $this->db->execute(
			'UPDATE ' . RemotePostSchema::TABLE
			. ' SET content = :content, content_warning = :content_warning, updated_at = :updated_at,'
			. ' audience = COALESCE(:audience, audience),'
			. ' object_type = COALESCE(:object_type, object_type),'
			. ' object_metadata = :object_metadata,'
			. ' reply_policy = COALESCE(:reply_policy, reply_policy),'
			. ' hashtags = COALESCE(:hashtags, hashtags)'
			. ' WHERE object_id = :object_id AND actor_id = :actor_id'
			. ' AND kind = :kind AND deleted_at IS NULL',
			[
				'object_id' => $objectId,
				'actor_id' => $actorId,
				'content' => $content,
				'content_warning' => $contentWarning,
				'updated_at' => Time::format($updatedAt),
				'audience' => $audience?->value,
				'object_type' => $objectType?->value,
				'object_metadata' => $metadata?->toJson(),
				'reply_policy' => $replyPolicy?->toJson(),
				'hashtags' => $hashtags === null ? null : $this->hashtagsJson($hashtags),
				'kind' => RemotePostKind::Post->value,
			],
		) > 0;

		if ($updated) {
			// Boost rows snapshot the announced content; keep the snapshot
			// truthful by mirroring the original's new revision. Their own
			// audience and timestamps belong to the Announce, not the edit.
			$this->db->execute(
				'UPDATE ' . RemotePostSchema::TABLE
				. ' SET content = :content, content_warning = :content_warning,'
				. ' object_type = COALESCE(:object_type, object_type),'
				. ' object_metadata = :object_metadata,'
				. ' reply_policy = COALESCE(:reply_policy, reply_policy),'
				. ' hashtags = COALESCE(:hashtags, hashtags)'
				. ' WHERE object_id = :object_id AND kind = :kind AND deleted_at IS NULL',
				[
					'object_id' => $objectId,
					'content' => $content,
					'content_warning' => $contentWarning,
					'object_type' => $objectType?->value,
					'object_metadata' => $metadata?->toJson(),
					'reply_policy' => $replyPolicy?->toJson(),
					'hashtags' => $hashtags === null ? null : $this->hashtagsJson($hashtags),
					'kind' => RemotePostKind::Boost->value,
				],
			);

			if ($hashtags !== null) {
				// The tag index mirrors the stored set: rewrite it for every
				// live row of the object so an edit that drops a tag cannot
				// leave the old tag searchable.
				$rows = $this->db->fetchAll(
					'SELECT activity_id FROM ' . RemotePostSchema::TABLE
					. ' WHERE object_id = :object_id AND deleted_at IS NULL',
					['object_id' => $objectId],
				);
				foreach ($rows as $row) {
					$this->writeHashtags((string) $row['activity_id'], $hashtags);
				}
			}
		}

		return $updated;
	}

	public function softDeleteBoostsByObjectId(
		string $objectId,
		DateTimeImmutable $deletedAt,
	): int {
		return $this->db->execute(
			'UPDATE ' . RemotePostSchema::TABLE
			. ' SET deleted_at = :deleted_at'
			. ' WHERE object_id = :object_id AND kind = :kind AND deleted_at IS NULL',
			[
				'object_id' => $objectId,
				'deleted_at' => Time::format($deletedAt),
				'kind' => RemotePostKind::Boost->value,
			],
		);
	}

	public function softDeleteByActivityId(
		string $activityId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool {
		return $this->db->execute(
			'UPDATE ' . RemotePostSchema::TABLE
			. ' SET deleted_at = :deleted_at'
			. ' WHERE activity_id = :activity_id AND actor_id = :actor_id AND deleted_at IS NULL',
			[
				'activity_id' => $activityId,
				'actor_id' => $actorId,
				'deleted_at' => Time::format($deletedAt),
			],
		) > 0;
	}

	public function softDeletePostByObjectId(
		string $objectId,
		string $actorId,
		DateTimeImmutable $deletedAt,
	): bool {
		return $this->db->execute(
			'UPDATE ' . RemotePostSchema::TABLE
			. ' SET deleted_at = :deleted_at'
			. ' WHERE object_id = :object_id AND actor_id = :actor_id'
			. ' AND kind = :kind AND deleted_at IS NULL',
			[
				'object_id' => $objectId,
				'actor_id' => $actorId,
				'kind' => RemotePostKind::Post->value,
				'deleted_at' => Time::format($deletedAt),
			],
		) > 0;
	}

	public function timelineForActors(
		array $actorIds,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		$actorIds = array_values(array_unique($actorIds));
		if ($actorIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($actorIds as $index => $actorId) {
			$name = 'actor_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $actorId;
		}

		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
			. ' WHERE deleted_at IS NULL'
			. ' AND actor_id IN (' . implode(', ', $placeholders) . ')';

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (published_at < :before OR (published_at = :before_equal AND activity_id < :before_id))';
			$parameters['before'] = Time::format($before->publishedAt);
			$parameters['before_equal'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		if ($after instanceof TimelineCursor) {
			$sql .= ' AND (published_at > :after OR (published_at = :after_equal AND activity_id > :after_id))';
			$parameters['after'] = Time::format($after->publishedAt);
			$parameters['after_equal'] = Time::format($after->publishedAt);
			$parameters['after_id'] = $after->id;
		} elseif ($after !== null) {
			$sql .= ' AND published_at > :after';
			$parameters['after'] = Time::format($after);
		}

		$sql .= ' ORDER BY published_at DESC, activity_id DESC LIMIT ' . max(1, $limit);

		return array_map(
			fn (array $row): RemotePost => $this->hydrate($row),
			$this->db->fetchAll($sql, $parameters),
		);
	}

	public function publicPostsSince(DateTimeImmutable $since, int $limit): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
			. " WHERE deleted_at IS NULL AND kind = '" . RemotePostKind::Post->value . "'"
			. " AND audience = '" . Visibility::Public->value . "'"
			. ' AND published_at >= :since'
			. ' ORDER BY published_at DESC, activity_id DESC LIMIT ' . max(1, $limit),
			['since' => Time::format($since)],
		);

		return array_map(
			fn (array $row): RemotePost => $this->hydrate($row),
			$rows,
		);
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
		return $this->federatedTimeline($limit, $before, $hideReplies, [$hashtag], $after);
	}

	public function followedHashtagTimeline(
		array $hashtags,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
	): array {
		$wanted = [];
		foreach ($hashtags as $hashtag) {
			if (is_string($hashtag) && $hashtag !== '') {
				$wanted[$hashtag] = $hashtag;
			}
		}
		$wanted = array_values($wanted);
		if ($wanted === []) {
			return [];
		}

		return $this->federatedTimeline($limit, $before, $hideReplies, $wanted);
	}

	/**
	 * The fail-closed federated corpus shared by the three timeline reads.
	 *
	 * Only live `Post` rows whose stored audience is `public` qualify —
	 * followers-only, direct, unlisted and never-verified (`null`) audiences
	 * never appear, boosts and deleted rows are excluded, and at most one
	 * row per object id survives: the newest live delivery, matching
	 * {@see findPostByObjectId()}'s rule. `$hashtags` narrows the page to
	 * rows whose tag index carries any of the given normalized tags.
	 *
	 * @param list<string>|null $hashtags
	 *
	 * @return list<RemotePost>
	 */
	private function federatedTimeline(
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before,
		bool $hideReplies,
		?array $hashtags = null,
		DateTimeImmutable|TimelineCursor|null $after = null,
	): array {
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE . ' r'
			. " WHERE r.deleted_at IS NULL AND r.kind = '" . RemotePostKind::Post->value . "'"
			. " AND r.audience = '" . Visibility::Public->value . "'"
			. ($hideReplies ? ' AND r.in_reply_to_id IS NULL' : '')
			// One member per object: a redelivery under a fresh activity id is
			// the same post, and only its newest live row survives.
			. ' AND NOT EXISTS ('
			. 'SELECT 1 FROM ' . RemotePostSchema::TABLE . ' newer'
			. ' WHERE newer.object_id = r.object_id AND newer.kind = r.kind'
			. ' AND newer.deleted_at IS NULL'
			. ' AND (newer.published_at > r.published_at'
			. ' OR (newer.published_at = r.published_at AND newer.activity_id > r.activity_id))'
			. ')';
		$parameters = [];

		if ($hashtags !== null) {
			$placeholders = [];
			foreach ($hashtags as $index => $hashtag) {
				$name = 'hashtag_' . $index;
				$placeholders[] = ':' . $name;
				$parameters[$name] = $hashtag;
			}
			$sql .= ' AND EXISTS ('
				. 'SELECT 1 FROM ' . RemotePostSchema::TAG_TABLE . ' t'
				. ' WHERE t.activity_id = r.activity_id'
				. ' AND t.hashtag IN (' . implode(', ', $placeholders) . ')'
				. ')';
		}

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (r.published_at < :before OR (r.published_at = :before_equal AND r.activity_id < :before_id))';
			$parameters['before'] = Time::format($before->publishedAt);
			$parameters['before_equal'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND r.published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		if ($after instanceof TimelineCursor) {
			$sql .= ' AND (r.published_at > :after OR (r.published_at = :after_equal AND r.activity_id > :after_id))';
			$parameters['after'] = Time::format($after->publishedAt);
			$parameters['after_equal'] = Time::format($after->publishedAt);
			$parameters['after_id'] = $after->id;
		} elseif ($after !== null) {
			$sql .= ' AND r.published_at > :after';
			$parameters['after'] = Time::format($after);
		}

		$sql .= ' ORDER BY r.published_at DESC, r.activity_id DESC LIMIT ' . max(1, $limit);

		try {
			$rows = $this->db->fetchAll($sql, $parameters);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The federated timeline could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): RemotePost => $this->hydrate($row), $rows);
	}

	/**
	 * Replaces the tag index rows of one activity.
	 *
	 * @param list<string> $hashtags
	 */
	private function writeHashtags(string $activityId, array $hashtags): void
	{
		$hashtags = array_values(array_unique(array_filter(
			$hashtags,
			static fn (mixed $hashtag): bool => is_string($hashtag) && $hashtag !== '',
		)));

		try {
			$this->db->transaction(function (Connection $db) use ($activityId, $hashtags): void {
				$db->execute(
					'DELETE FROM ' . RemotePostSchema::TAG_TABLE
					. ' WHERE activity_id = :activity_id',
					['activity_id' => $activityId],
				);

				foreach ($hashtags as $position => $hashtag) {
					$db->execute(
						'INSERT INTO ' . RemotePostSchema::TAG_TABLE
						. ' (activity_id, hashtag, position) VALUES'
						. ' (:activity_id, :hashtag, :position)',
						[
							'activity_id' => $activityId,
							'hashtag' => $hashtag,
							'position' => $position,
						],
					);
				}
			});
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The remote post hashtags could not be stored.', 0, $exception);
		}
	}

	/**
	 * @param list<string> $hashtags
	 */
	private function hashtagsJson(array $hashtags): string
	{
		return json_encode(
			array_values(array_unique(array_filter(
				$hashtags,
				static fn (mixed $hashtag): bool => is_string($hashtag) && $hashtag !== '',
			))),
			JSON_THROW_ON_ERROR,
		);
	}

	public function linkAttachments(string $activityId, array $attachmentIds, ?array $altTexts = null): void
	{
		$attachmentIds = array_values(array_unique($attachmentIds));
		if (count($attachmentIds) > self::MAX_ATTACHMENTS) {
			throw new DatabaseException('Too many attachments for one remote post.');
		}

		try {
			$this->db->transaction(function (Connection $db) use ($activityId, $attachmentIds, $altTexts): void {
				$db->execute(
					'DELETE FROM ' . RemotePostSchema::ATTACHMENT_TABLE
					. ' WHERE activity_id = :activity_id',
					['activity_id' => $activityId],
				);

				foreach ($attachmentIds as $position => $attachmentId) {
					$db->execute(
						'INSERT INTO ' . RemotePostSchema::ATTACHMENT_TABLE
						. ' (activity_id, attachment_id, position, alt_text) VALUES'
						. ' (:activity_id, :attachment_id, :position, :alt_text)',
						[
							'activity_id' => $activityId,
							'attachment_id' => $attachmentId,
							'position' => $position,
							'alt_text' => $altTexts[$attachmentId] ?? null,
						],
					);
				}
			});
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The remote post attachments could not be linked.', 0, $exception);
		}
	}

	public function remoteDomainCount(): int
	{
		$rows = $this->db->fetchAll(
			'SELECT actor_id FROM ' . RemotePostSchema::TABLE . ' WHERE deleted_at IS NULL',
		);

		$domains = [];
		foreach ($rows as $row) {
			$host = parse_url((string) $row['actor_id'], PHP_URL_HOST);
			if (is_string($host) && $host !== '') {
				$domains[strtolower($host)] = true;
			}
		}

		return count($domains);
	}

	public function postsForAttachment(string $attachmentId): array
	{
		try {
			$rows = $this->db->fetchAll(
				'SELECT p.* FROM ' . RemotePostSchema::TABLE . ' p'
				. ' JOIN ' . RemotePostSchema::ATTACHMENT_TABLE . ' l ON l.activity_id = p.activity_id'
				. ' WHERE l.attachment_id = :attachment_id'
				. ' ORDER BY p.published_at DESC, p.activity_id DESC',
				['attachment_id' => $attachmentId],
			);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote posts for an attachment could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): RemotePost => $this->hydrate($row), $rows);
	}

	public function isAttachmentLinked(string $attachmentId): bool
	{
		try {
			return (int) $this->db->fetchValue(
				'SELECT COUNT(*) FROM ' . RemotePostSchema::ATTACHMENT_TABLE
				. ' WHERE attachment_id = :attachment_id',
				['attachment_id' => $attachmentId],
			) > 0;
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote attachment links could not be read.', 0, $exception);
		}
	}

	public function attachmentIdsFor(array $activityIds): array
	{
		$activityIds = array_values(array_unique($activityIds));
		if ($activityIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($activityIds as $index => $activityId) {
			$name = 'activity_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $activityId;
		}

		$rows = $this->db->fetchAll(
			'SELECT activity_id, attachment_id FROM ' . RemotePostSchema::ATTACHMENT_TABLE
			. ' WHERE activity_id IN (' . implode(', ', $placeholders) . ')'
			. ' ORDER BY activity_id, position',
			$parameters,
		);

		$result = [];
		foreach ($rows as $row) {
			$result[(string) $row['activity_id']][] = (string) $row['attachment_id'];
		}

		return $result;
	}

	public function attachmentAltTextsFor(array $activityIds): array
	{
		$activityIds = array_values(array_unique($activityIds));
		if ($activityIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($activityIds as $index => $activityId) {
			$name = 'activity_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $activityId;
		}

		$rows = $this->db->fetchAll(
			'SELECT activity_id, attachment_id, alt_text FROM ' . RemotePostSchema::ATTACHMENT_TABLE
			. ' WHERE activity_id IN (' . implode(', ', $placeholders) . ')'
			. ' ORDER BY activity_id, position',
			$parameters,
		);

		$result = [];
		foreach ($rows as $row) {
			$altText = $row['alt_text'] ?? null;
			$result[(string) $row['activity_id']][(string) $row['attachment_id']] =
				is_string($altText) ? $altText : null;
		}

		return $result;
	}

	public function setMediaUrls(string $activityId, array $mediaUrls): void
	{
		$mediaUrls = array_values(array_unique(array_filter(
			$mediaUrls,
			static fn (mixed $url): bool => is_string($url) && $url !== '',
		)));

		try {
			$this->db->execute(
				'UPDATE ' . RemotePostSchema::TABLE . ' SET media_urls = :media_urls'
				. ' WHERE activity_id = :activity_id',
				[
					'activity_id' => $activityId,
					'media_urls' => json_encode($mediaUrls, JSON_THROW_ON_ERROR),
				],
			);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The remote post media URLs could not be stored.', 0, $exception);
		}
	}

	public function mediaUrlsFor(array $activityIds): array
	{
		$activityIds = array_values(array_unique($activityIds));
		if ($activityIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($activityIds as $index => $activityId) {
			$name = 'activity_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $activityId;
		}

		try {
			$rows = $this->db->fetchAll(
				'SELECT activity_id, media_urls FROM ' . RemotePostSchema::TABLE
				. ' WHERE activity_id IN (' . implode(', ', $placeholders) . ')'
				. ' AND media_urls IS NOT NULL',
				$parameters,
			);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote post media URLs could not be read.', 0, $exception);
		}

		$result = [];
		foreach ($rows as $row) {
			$decoded = json_decode((string) $row['media_urls'], true);
			if (!is_array($decoded)) {
				continue;
			}

			$result[(string) $row['activity_id']] = array_values(array_filter(
				$decoded,
				static fn (mixed $url): bool => is_string($url),
			));
		}

		return $result;
	}

	public function replyCountsForObjects(array $objectIds): array
	{
		$objectIds = array_values(array_unique($objectIds));
		$counts = array_fill_keys($objectIds, 0);
		if ($objectIds === []) {
			return $counts;
		}

		$placeholders = [];
		$parameters = ['kind' => RemotePostKind::Post->value];
		foreach ($objectIds as $index => $objectId) {
			$name = 'object_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $objectId;
		}

		$rows = $this->db->fetchAll(
			'SELECT in_reply_to_id, COUNT(*) AS total FROM ' . RemotePostSchema::TABLE
			. ' WHERE deleted_at IS NULL AND kind = :kind'
			. ' AND in_reply_to_id IN (' . implode(', ', $placeholders) . ')'
			. ' GROUP BY in_reply_to_id',
			$parameters,
		);

		foreach ($rows as $row) {
			$counts[(string) $row['in_reply_to_id']] = (int) $row['total'];
		}

		return $counts;
	}

	public function boostsForObject(string $objectId): array
	{
		try {
			$rows = $this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE
				. ' WHERE object_id = :object_id AND kind = :kind AND deleted_at IS NULL'
				. ' ORDER BY published_at ASC, activity_id ASC',
				[
					'object_id' => $objectId,
					'kind' => RemotePostKind::Boost->value,
				],
			);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote boosts for an object could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): RemotePost => $this->hydrate($row), $rows);
	}

	public function boostsForObjectPage(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE . ' r'
			. ' WHERE r.object_id = :object_id AND r.kind = :kind AND r.deleted_at IS NULL'
			// One member per actor: a retransmitted Announce under a fresh
			// activity id is the same boost, and only its newest row survives.
			. ' AND NOT EXISTS ('
			. 'SELECT 1 FROM ' . RemotePostSchema::TABLE . ' newer'
			. ' WHERE newer.object_id = r.object_id AND newer.kind = r.kind'
			. ' AND newer.actor_id = r.actor_id AND newer.deleted_at IS NULL'
			. ' AND (newer.published_at > r.published_at'
			. ' OR (newer.published_at = r.published_at AND newer.activity_id > r.activity_id))'
			. ')';
		$parameters = [
			'object_id' => $objectId,
			'kind' => RemotePostKind::Boost->value,
		];

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (r.published_at < :before OR (r.published_at = :before_equal AND r.actor_id < :before_id))';
			$parameters['before'] = Time::format($before->publishedAt);
			$parameters['before_equal'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND r.published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY r.published_at DESC, r.actor_id DESC LIMIT ' . max(1, $limit);

		try {
			$rows = $this->db->fetchAll($sql, $parameters);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote boosts for an object could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): RemotePost => $this->hydrate($row), $rows);
	}

	public function quotesForObject(string $objectId, int $limit, DateTimeImmutable|TimelineCursor|null $before = null): array
	{
		$sql = 'SELECT ' . self::COLUMNS . ' FROM ' . RemotePostSchema::TABLE . ' r'
			. ' WHERE r.quoted_object_id = :object_id AND r.kind = :kind AND r.deleted_at IS NULL'
			// One member per quoted post: the same rule as
			// findPostByObjectId(), the newest live row wins.
			. ' AND NOT EXISTS ('
			. 'SELECT 1 FROM ' . RemotePostSchema::TABLE . ' newer'
			. ' WHERE newer.quoted_object_id = r.quoted_object_id AND newer.object_id = r.object_id'
			. ' AND newer.kind = r.kind AND newer.deleted_at IS NULL'
			. ' AND (newer.published_at > r.published_at'
			. ' OR (newer.published_at = r.published_at AND newer.activity_id > r.activity_id))'
			. ')';
		$parameters = [
			'object_id' => $objectId,
			'kind' => RemotePostKind::Post->value,
		];

		if ($before instanceof TimelineCursor) {
			$sql .= ' AND (r.published_at < :before OR (r.published_at = :before_equal AND r.object_id < :before_id))';
			$parameters['before'] = Time::format($before->publishedAt);
			$parameters['before_equal'] = Time::format($before->publishedAt);
			$parameters['before_id'] = $before->id;
		} elseif ($before !== null) {
			$sql .= ' AND r.published_at < :before';
			$parameters['before'] = Time::format($before);
		}

		$sql .= ' ORDER BY r.published_at DESC, r.object_id DESC LIMIT ' . max(1, $limit);

		try {
			$rows = $this->db->fetchAll($sql, $parameters);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote quotes for an object could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): RemotePost => $this->hydrate($row), $rows);
	}

	public function boostCountsForObjects(array $objectIds): array
	{
		$objectIds = array_values(array_unique($objectIds));
		$counts = array_fill_keys($objectIds, 0);
		if ($objectIds === []) {
			return $counts;
		}

		$placeholders = [];
		$parameters = ['kind' => RemotePostKind::Boost->value];
		foreach ($objectIds as $index => $objectId) {
			$name = 'object_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $objectId;
		}

		try {
			$rows = $this->db->fetchAll(
				'SELECT object_id, COUNT(DISTINCT actor_id) AS total FROM ' . RemotePostSchema::TABLE
				. ' WHERE deleted_at IS NULL AND kind = :kind'
				. ' AND object_id IN (' . implode(', ', $placeholders) . ')'
				. ' GROUP BY object_id',
				$parameters,
			);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('Remote boost counts for objects could not be read.', 0, $exception);
		}

		foreach ($rows as $row) {
			$counts[(string) $row['object_id']] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): RemotePost
	{
		return new RemotePost(
			activityId: (string) $row['activity_id'],
			objectId: (string) $row['object_id'],
			actorId: (string) $row['actor_id'],
			kind: RemotePostKind::from((string) $row['kind']),
			content: (string) $row['content'],
			contentWarning: $row['content_warning'] === null ? null : (string) $row['content_warning'],
			publishedAt: Time::parse((string) $row['published_at']),
			objectAuthorId: $row['object_author_id'] === null ? null : (string) $row['object_author_id'],
			deletedAt: $row['deleted_at'] === null ? null : Time::parse((string) $row['deleted_at']),
			updatedAt: ($row['updated_at'] ?? null) === null ? null : Time::parse((string) $row['updated_at']),
			objectType: RemoteObjectType::tryFrom((string) ($row['object_type'] ?? 'note')) ?? RemoteObjectType::Note,
			metadata: RemoteObjectMetadata::fromStored(
				isset($row['object_metadata']) && is_string($row['object_metadata']) ? $row['object_metadata'] : null,
			),
			quotedObjectId: ($row['quoted_object_id'] ?? null) === null ? null : (string) $row['quoted_object_id'],
			inReplyToId: ($row['in_reply_to_id'] ?? null) === null ? null : (string) $row['in_reply_to_id'],
			audience: ($row['audience'] ?? null) === null ? null : Visibility::tryFrom((string) $row['audience']),
			replyPolicy: RemoteReplyPolicy::fromJson(($row['reply_policy'] ?? null) === null ? null : (string) $row['reply_policy']),
			hashtags: $this->hashtagsFromStored($row['hashtags'] ?? null),
		);
	}

	/**
	 * @return list<string>
	 */
	private function hashtagsFromStored(mixed $stored): array
	{
		if (!is_string($stored) || $stored === '') {
			return [];
		}

		$decoded = json_decode($stored, true);
		if (!is_array($decoded)) {
			return [];
		}

		return array_values(array_filter(
			$decoded,
			static fn (mixed $hashtag): bool => is_string($hashtag) && $hashtag !== '',
		));
	}
}
