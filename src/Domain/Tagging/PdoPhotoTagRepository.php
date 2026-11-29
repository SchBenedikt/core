<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Tagging;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

use function array_map;

/**
 * Photo tags in SQL.
 *
 * `replaceForPost` runs inside the connection's transaction so a post never
 * shows half of a submitted list. Cursor paging compares the stored
 * second-precision timestamp as text, which orders chronologically on every
 * supported driver.
 */
final class PdoPhotoTagRepository implements PhotoTagRepository
{
	private const COLUMNS = 'post_id, subject, actor_id, handle, local_id, tagged_by, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function replaceForPost(string $postId, array $tags): void
	{
		try {
			$this->db->transaction(function () use ($postId, $tags): void {
				$this->db->execute(
					'DELETE FROM ' . PhotoTagSchema::TABLE . ' WHERE post_id = :post_id',
					['post_id' => $postId],
				);

				foreach ($tags as $tag) {
					if ($tag->postId !== $postId) {
						throw new DatabaseException('A photo tag belongs to a different post.');
					}

					$this->db->execute(
						'INSERT INTO ' . PhotoTagSchema::TABLE . ' (' . self::COLUMNS . ')'
						. ' VALUES (:post_id, :subject, :actor_id, :handle, :local_id, :tagged_by, :created_at)',
						[
							'post_id' => $tag->postId,
							'subject' => $tag->subject,
							'actor_id' => $tag->actorId,
							'handle' => $tag->handle,
							'local_id' => $tag->localId,
							'tagged_by' => $tag->taggedBy,
							'created_at' => Time::format($tag->createdAt),
						],
					);
				}
			});
		} catch (DatabaseException $exception) {
			throw $exception;
		} catch (Throwable $exception) {
			throw new DatabaseException('The photo tags could not be stored.', 0, $exception);
		}
	}

	public function tagsForPost(string $postId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . PhotoTagSchema::TABLE
			. ' WHERE post_id = :post_id ORDER BY created_at, subject',
			['post_id' => $postId],
		);

		return array_map(fn (array $row): PhotoTag => $this->tagFromRow($row), $rows);
	}

	public function remove(string $postId, string $subject): bool
	{
		return $this->db->execute(
			'DELETE FROM ' . PhotoTagSchema::TABLE
			. ' WHERE post_id = :post_id AND subject = :subject',
			['post_id' => $postId, 'subject' => $subject],
		) > 0;
	}

	public function tagsForSubject(
		string $subject,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforePostId = null,
	): array {
		$parameters = ['subject' => $subject, 'limit' => max(1, $limit)];
		$cursor = '';
		if ($before !== null && $beforePostId !== null) {
			$cursor = ' AND (created_at < :before_created_at'
				. ' OR (created_at = :before_created_at_eq AND post_id < :before_post_id))';
			$parameters['before_created_at'] = Time::format($before);
			$parameters['before_created_at_eq'] = Time::format($before);
			$parameters['before_post_id'] = $beforePostId;
		}

		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . PhotoTagSchema::TABLE
			. ' WHERE subject = :subject' . $cursor
			. ' ORDER BY created_at DESC, post_id DESC'
			. ' LIMIT :limit',
			$parameters,
		);

		return array_map(fn (array $row): PhotoTag => $this->tagFromRow($row), $rows);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function tagFromRow(array $row): PhotoTag
	{
		return new PhotoTag(
			(string) $row['post_id'],
			(string) $row['subject'],
			(string) $row['actor_id'],
			(string) $row['handle'],
			$row['local_id'] === null || $row['local_id'] === '' ? null : (string) $row['local_id'],
			Time::parse((string) $row['created_at']),
			(string) $row['tagged_by'],
		);
	}
}
