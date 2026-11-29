<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Post\Visibility;

/**
 * One step of the seeded social-write sequence.
 *
 * The descriptor is data, not a closure, so the same stream replays
 * identically on the PDO and the in-memory assembly: the generator only
 * decides *what* happens next, the world decides *how*.
 */
final readonly class SocialWriteOp
{
	public const CREATE_POST = 'create_post';

	public const EDIT_POST = 'edit_post';

	public const DELETE_POST = 'delete_post';

	public const FOLLOW_REMOTE = 'follow_remote';

	public const UNFOLLOW_REMOTE = 'unfollow_remote';

	public const LIKE_REMOTE = 'like_remote';

	public const UNLIKE_REMOTE = 'unlike_remote';

	public const BOOST_REMOTE = 'boost_remote';

	public const UNBOOST_REMOTE = 'unboost_remote';

	public const BOOST_LOCAL = 'boost_local';

	public const UNBOOST_LOCAL = 'unboost_local';

	public const FAVOURITE = 'favourite';

	public const UNFAVOURITE = 'unfavourite';

	public const VOTE_POLL = 'vote_poll';

	public const UPLOAD_MEDIA = 'upload_media';

	public const DISCARD_MEDIA = 'discard_media';

	public const FOLLOW_LOCAL = 'follow_local';

	public const UNFOLLOW_LOCAL = 'unfollow_local';

	/**
	 * @param string|null $targetId post id, actor id or attachment id, by kind
	 * @param string|null $aux      secondary target, e.g. a remote object id or inbox url
	 * @param list<int>|null $positions poll option positions for VOTE_POLL
	 */
	public function __construct(
		public string $kind,
		public string $userId = '',
		public ?string $targetId = null,
		public ?string $aux = null,
		public ?Visibility $visibility = null,
		public ?string $content = null,
		public bool $withPoll = false,
		public bool $withAttachment = false,
		public ?array $positions = null,
	) {
	}

	/**
	 * A one-line description used in failure messages so a red run names
	 * the seed and the exact operation that broke an invariant.
	 */
	public function describe(): string
	{
		$parts = [$this->kind];
		if ($this->userId !== '') {
			$parts[] = 'user=' . $this->userId;
		}
		if ($this->targetId !== null) {
			$parts[] = 'target=' . $this->targetId;
		}
		if ($this->aux !== null) {
			$parts[] = 'aux=' . $this->aux;
		}
		if ($this->visibility !== null) {
			$parts[] = 'visibility=' . $this->visibility->value;
		}

		return implode(' ', $parts);
	}
}
