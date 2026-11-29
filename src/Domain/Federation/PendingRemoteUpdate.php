<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * An edit that arrived before the post it belongs to.
 *
 * A peer may deliver `Update` before its `Create` (or the deliveries may
 * arrive out of order). The revision is held for a bounded time and applied
 * when the post is stored, so the first version a follower sees is not
 * silently the superseded one. The row is keyed by object id and actor: only
 * the author that owns the object can fill it in later.
 *
 * `content` and `contentWarning` mirror the resolved revision for readers
 * that predate typed updates; `revision` carries the sanitized embedded
 * object so the full merge — type, title, event and media included — is
 * replayed against the created post. Rows written before `revision` existed
 * carry null and apply text only.
 */
final readonly class PendingRemoteUpdate
{
	/** Remote content is peer-controlled; keep one entry small and bounded. */
	public const MAX_CONTENT_LENGTH = 10_000;

	/**
	 * @param array<string, mixed>|null $revision the sanitized embedded object
	 *        the edit claimed, bounded by the factory before storage
	 */
	public function __construct(
		public string $objectId,
		public string $actorId,
		public string $activityId,
		public string $content,
		public ?string $contentWarning,
		public DateTimeImmutable $updatedAt,
		public DateTimeImmutable $receivedAt,
		/** The audience the edit claims; null when it addresses nobody. */
		public ?Visibility $audience = null,
		public ?array $revision = null,
	) {
		if ($objectId === '' || $actorId === '' || $activityId === '') {
			throw new InvalidArgumentException('A pending update needs an object, an actor and an activity.');
		}

		if (mb_strlen($objectId) > RemotePost::MAX_ID_LENGTH || mb_strlen($activityId) > RemotePost::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('A pending update id is too long.');
		}

		if (mb_strlen($actorId) > RemotePost::MAX_ACTOR_LENGTH) {
			throw new InvalidArgumentException('A pending update actor is too long.');
		}

		// A media-only or typed edit legitimately has no body.
		if (mb_strlen($content) > self::MAX_CONTENT_LENGTH) {
			throw new InvalidArgumentException('A pending update needs bounded content.');
		}

		if ($contentWarning !== null && mb_strlen($contentWarning) > RemotePost::MAX_WARNING_LENGTH) {
			throw new InvalidArgumentException('A pending update warning is too long.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'object_id' => $this->objectId,
			'actor_id' => $this->actorId,
			'activity_id' => $this->activityId,
			'content' => $this->content,
			'content_warning' => $this->contentWarning,
			'updated_at' => Time::format($this->updatedAt),
			'received_at' => Time::format($this->receivedAt),
			'revision' => $this->revision,
		];
	}
}
