<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use InvalidArgumentException;

/**
 * A GoToSocial-style authorization for one remote actor to reply to one of
 * this instance's posts.
 *
 * A grant answers a `gts:ReplyRequest`: the remote server asked whether its
 * actor may reply to a local post whose reply rule admitted it. The id is
 * derived from the target and reply object, so a repeated request finds the
 * same row, and the stored grant is what the dereferenceable
 * `ReplyAuthorization` document resolves. There is no revocation state: the
 * document re-checks the post's current rule and visibility on every read,
 * so a tightened rule or a deleted post withdraws the authorization without
 * touching the row.
 */
final readonly class ReplyGrant
{
	public const MAX_URL_LENGTH = 1024;

	public const MAX_ACTOR_LENGTH = 255;

	public function __construct(
		public string $id,
		public string $targetObjectId,
		public string $replyObjectId,
		public string $replyActorId,
		public string $authorId,
		public \DateTimeImmutable $createdAt,
	) {
		foreach ([$this->id, $this->targetObjectId, $this->replyObjectId] as $value) {
			if ($value === '') {
				throw new InvalidArgumentException('A reply grant needs an id, a target and a reply object.');
			}
		}

		if (mb_strlen($this->id) > 64
			|| mb_strlen($this->targetObjectId) > self::MAX_URL_LENGTH
			|| mb_strlen($this->replyObjectId) > self::MAX_URL_LENGTH
		) {
			throw new InvalidArgumentException('A reply grant id or object URL is too long.');
		}

		if ($this->replyActorId === '' || mb_strlen($this->replyActorId) > self::MAX_ACTOR_LENGTH
			|| $this->authorId === '' || mb_strlen($this->authorId) > self::MAX_ACTOR_LENGTH
		) {
			throw new InvalidArgumentException('A reply grant needs bounded actor and author ids.');
		}
	}
}
