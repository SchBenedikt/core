<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Tagging;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * One account named in one post's photo.
 *
 * A tag is deliberately not a mention in the content: it names somebody in
 * the picture without rewriting the text the author wrote, and it never
 * widens who may see the post. `subject` is the stable key the "tagged"
 * lookups match — the local user id for a local account, the canonical
 * actor id for a remote one — while `actorId`, `handle` and `localId`
 * carry the display and delivery details a presenter needs.
 */
final readonly class PhotoTag
{
	public const MAX_POST_ID_LENGTH = 64;

	public const MAX_HANDLE_LENGTH = 255;

	public const MAX_ACTOR_ID_LENGTH = 512;

	public function __construct(
		public string $postId,
		public string $subject,
		public string $actorId,
		public string $handle,
		public ?string $localId,
		public DateTimeImmutable $createdAt,
		public string $taggedBy = '',
	) {
		if (trim($postId) === '' || mb_strlen($postId) > self::MAX_POST_ID_LENGTH) {
			throw new InvalidArgumentException('A photo tag needs a bounded post id.');
		}

		foreach (['subject' => $subject, 'actor id' => $actorId, 'handle' => $handle] as $label => $value) {
			$limit = $label === 'handle' ? self::MAX_HANDLE_LENGTH : self::MAX_ACTOR_ID_LENGTH;
			if (trim($value) === '' || mb_strlen($value) > $limit) {
				throw new InvalidArgumentException('A photo tag needs a bounded ' . $label . '.');
			}
		}

		if ($localId !== null && (trim($localId) === '' || mb_strlen($localId) > self::MAX_ACTOR_ID_LENGTH)) {
			throw new InvalidArgumentException('A photo tag local id is not bounded.');
		}

		if (mb_strlen($taggedBy) > self::MAX_ACTOR_ID_LENGTH) {
			throw new InvalidArgumentException('A photo tag author is not bounded.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'post_id' => $this->postId,
			'subject' => $this->subject,
			'actor_id' => $this->actorId,
			'handle' => $this->handle,
			'local_id' => $this->localId,
			'tagged_by' => $this->taggedBy,
			'created_at' => Time::format($this->createdAt),
		];
	}
}
