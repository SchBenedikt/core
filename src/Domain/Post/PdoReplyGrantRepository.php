<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use Throwable;

final class PdoReplyGrantRepository implements ReplyGrantRepository
{
	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function insert(ReplyGrant $grant): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . ReplyGrantSchema::TABLE
				. ' (id, target_object_id, reply_object_id, reply_actor_id, author_id, created_at)'
				. ' VALUES (:id, :target_object_id, :reply_object_id, :reply_actor_id, :author_id, :created_at)',
				[
					'id' => $grant->id,
					'target_object_id' => $grant->targetObjectId,
					'reply_object_id' => $grant->replyObjectId,
					'reply_actor_id' => $grant->replyActorId,
					'author_id' => $grant->authorId,
					'created_at' => Time::format($grant->createdAt),
				],
			);
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The reply grant could not be stored.', 0, $exception);
		}
	}

	public function find(string $id): ?ReplyGrant
	{
		$row = $this->db->fetchOne(
			'SELECT * FROM ' . ReplyGrantSchema::TABLE . ' WHERE id = :id',
			['id' => $id],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): ReplyGrant
	{
		return new ReplyGrant(
			id: (string) $row['id'],
			targetObjectId: (string) $row['target_object_id'],
			replyObjectId: (string) $row['reply_object_id'],
			replyActorId: (string) $row['reply_actor_id'],
			authorId: (string) $row['author_id'],
			createdAt: Time::parse((string) $row['created_at']),
		);
	}
}
