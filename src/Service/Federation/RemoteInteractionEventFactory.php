<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Platform\Events\StreamEventDraft;

use function array_values;
use function array_unique;
use function in_array;

/**
 * Builds `status.interaction` stream events for remote engagement.
 *
 * A remote Like, EmojiReact, reply or Announce changes the engagement a
 * stored status carries, but produces no lifecycle event of its own: the
 * status was never created or deleted here. This factory emits one canonical
 * interaction draft instead, so stream clients can invalidate cached counts
 * and refresh viewer state without polling.
 *
 * The draft always names two actors: `actorId` is the status owner whose
 * audience the event belongs to (a local post's author, or the remote
 * object's author), and `payload.actor_id` is the remote actor that actually
 * interacted. Recipients are resolved by the caller against that owner's
 * audience and filtered for hidden domains; the factory only fails closed —
 * a direct audience or an unverified remote audience publishes nothing.
 */
final class RemoteInteractionEventFactory
{
	public const EVENT = 'status.interaction';

	public const KIND_LIKE = 'like';

	public const KIND_EMOJI = 'emoji';

	public const KIND_REPLY = 'reply';

	public const KIND_BOOST = 'boost';

	private const KINDS = [
		self::KIND_LIKE,
		self::KIND_EMOJI,
		self::KIND_REPLY,
		self::KIND_BOOST,
	];

	/**
	 * An interaction a remote actor performed on a local post.
	 *
	 * The audience mirrors the local lifecycle events: public streams
	 * publicly, unlisted and followers stream to followers, and a direct post
	 * never streams an interaction — remote actors cannot legitimately reach
	 * one, so a draft here would only leak addressing.
	 *
	 * @param list<string> $recipientIds local accounts eligible for delivery
	 */
	public function forLocalPost(
		Post $post,
		string $remoteActorId,
		string $kind,
		bool $removed,
		?string $emoji,
		array $recipientIds,
		string $occurredAt,
	): ?StreamEventDraft {
		if ($post->visibility === Visibility::Direct) {
			return null;
		}

		$audience = $post->visibility === Visibility::Public
			? StreamAudience::Public
			: StreamAudience::Followers;

		return $this->draft(
			$post->authorId,
			$post->id,
			$remoteActorId,
			$kind,
			$removed,
			$emoji,
			$audience,
			$recipientIds,
			$occurredAt,
		);
	}

	/**
	 * An interaction a remote actor performed on a remote post.
	 *
	 * Only a verified non-direct audience may stream, exactly like the
	 * lifecycle deletes: a row whose audience was never proven fails closed
	 * rather than guessing from envelope addresses. The status owner stays
	 * the draft's actor so the event lands in the same audience bucket the
	 * object's own create event used.
	 *
	 * @param list<string> $recipientIds local accounts eligible for delivery
	 */
	public function forRemotePost(
		RemotePost $target,
		string $remoteActorId,
		string $kind,
		bool $removed,
		?string $emoji,
		array $recipientIds,
		string $occurredAt,
	): ?StreamEventDraft {
		if ($target->kind !== RemotePostKind::Post
			|| $target->audience === null
			|| $target->audience === Visibility::Direct
		) {
			return null;
		}

		return $this->draft(
			$target->actorId,
			$target->objectId,
			$remoteActorId,
			$kind,
			$removed,
			$emoji,
			$target->audience === Visibility::Public
				? StreamAudience::Public
				: StreamAudience::Followers,
			$recipientIds,
			$occurredAt,
		);
	}

	/**
	 * @param list<string> $recipientIds
	 */
	private function draft(
		string $statusActorId,
		string $statusId,
		string $remoteActorId,
		string $kind,
		bool $removed,
		?string $emoji,
		StreamAudience $audience,
		array $recipientIds,
		string $occurredAt,
	): ?StreamEventDraft {
		$recipients = array_values(array_unique($recipientIds));
		if ($recipients === []
			|| $statusActorId === ''
			|| $remoteActorId === ''
			|| !in_array($kind, self::KINDS, true)
		) {
			return null;
		}

		return new StreamEventDraft(
			name: self::EVENT,
			audience: $audience,
			actorId: $statusActorId,
			recipientIds: $recipients,
			payload: [
				'status_id' => $statusId,
				'actor_id' => $remoteActorId,
				'kind' => $kind,
				'removed' => $removed,
				'emoji' => $kind === self::KIND_EMOJI ? $emoji : null,
			],
			occurredAt: $occurredAt,
		);
	}
}
