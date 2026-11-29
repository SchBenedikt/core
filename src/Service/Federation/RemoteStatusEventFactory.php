<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Platform\Events\StreamEventDraft;
use AlohaSocial\Core\Support\HttpUrl;
use AlohaSocial\Core\Support\Time;

/** Builds home-scoped events for imported remote statuses. */
final class RemoteStatusEventFactory
{
	private const PUBLIC_COLLECTION = 'https://www.w3.org/ns/activitystreams#Public';

	/**
	 * @param array<string, mixed> $activity
	 * @param list<string> $recipientIds
	 */
	public function forCreate(RemotePost $post, array $activity, array $recipientIds, ?string $followersUrl = null): ?StreamEventDraft
	{
		return $this->forStatus('status.created', $post, $activity, $recipientIds, Time::format($post->publishedAt), $followersUrl);
	}

	/**
	 * @param array<string, mixed> $activity
	 * @param list<string> $recipientIds
	 */
	public function forUpdate(RemotePost $post, array $activity, array $recipientIds, ?string $followersUrl = null): ?StreamEventDraft
	{
		return $this->forStatus(
			'status.updated',
			$post,
			$activity,
			$recipientIds,
			Time::format($post->updatedAt ?? $post->publishedAt),
			$followersUrl,
		);
	}

	/**
	 * The create event for a stored boost.
	 *
	 * A boost is its own stream status, keyed by the Announce activity id —
	 * the same id the timeline shows — so its delete can never be mistaken
	 * for the boosted object's own lifecycle. Only the audience verified at
	 * ingest may stream: an Announce whose addressing proves nothing stays
	 * silent rather than guessing from envelope addresses alone.
	 *
	 * @param list<string> $recipientIds
	 */
	public function forAnnounce(RemotePost $post, array $recipientIds): ?StreamEventDraft
	{
		if ($post->kind !== RemotePostKind::Boost
			|| $recipientIds === []
			|| !in_array($post->audience, [Visibility::Public, Visibility::Followers], true)
		) {
			return null;
		}

		return new StreamEventDraft(
			name: 'status.created',
			audience: StreamAudience::Followers,
			actorId: $post->actorId,
			recipientIds: array_values(array_unique($recipientIds)),
			payload: $this->payload($post),
			occurredAt: Time::format($post->publishedAt),
		);
	}

	/**
	 * The delete event for a stored post or boost.
	 *
	 * The stored row's verified audience is the only signal trusted here: a
	 * Delete or Undo carries no object addressing of its own, so a row whose
	 * audience was never verified — or was verified restricted — fails closed
	 * and publishes nothing. The status id matches what the matching create
	 * published, so clients can pair the two events.
	 *
	 * @param list<string> $recipientIds
	 */
	public function forDelete(RemotePost $post, array $recipientIds, string $occurredAt): ?StreamEventDraft
	{
		if ($recipientIds === [] || !$this->audienceAllowsDelete($post)) {
			return null;
		}

		return new StreamEventDraft(
			name: 'status.deleted',
			audience: StreamAudience::Followers,
			actorId: $post->actorId,
			recipientIds: array_values(array_unique($recipientIds)),
			payload: $this->payload($post),
			occurredAt: $occurredAt,
		);
	}

	/**
	 * Whether the stored audience proves the object may have streamed.
	 *
	 * Boosts require a verified public or followers claim because their
	 * ingest-time audience already merged the envelope and the embedded
	 * object; a null claim means "unverifiable", never "probably fine".
	 * Posts keep the create path's rule: anything verified non-direct may
	 * have produced a create event, so its delete must be able to retract it.
	 */
	private function audienceAllowsDelete(RemotePost $post): bool
	{
		if ($post->kind === RemotePostKind::Boost) {
			return in_array($post->audience, [Visibility::Public, Visibility::Followers], true);
		}

		return $post->audience !== null && $post->audience !== Visibility::Direct;
	}

	/**
	 * The canonical stream id of the stored row plus, for a boost, the object
	 * it amplifies so a client can render the wrapper without a lookup.
	 *
	 * @return array<string, string>
	 */
	private function payload(RemotePost $post): array
	{
		if ($post->kind === RemotePostKind::Boost) {
			return [
				'status_id' => $post->activityId,
				'object_id' => $post->objectId,
			];
		}

		return ['status_id' => $post->objectId];
	}

	/**
	 * @param array<string, mixed> $activity
	 * @param list<string> $recipientIds
	 */
	private function forStatus(string $name, RemotePost $post, array $activity, array $recipientIds, string $occurredAt, ?string $followersUrl): ?StreamEventDraft
	{
		if ($post->kind !== RemotePostKind::Post || $recipientIds === []) {
			return null;
		}

		// The audience resolved at ingest is verified against the actor's
		// advertised followers collection; trust it instead of re-parsing
		// to/cc, which cannot know a nonstandard followers URL. Rows stored
		// before the audience column existed fall back to the raw addresses.
		if ($post->audience !== null) {
			if ($post->audience === Visibility::Direct) {
				return null;
			}
		} else {
			$object = $activity['object'] ?? null;
			if (!is_array($object)) {
				return null;
			}

			$to = $object['to'] ?? $activity['to'] ?? [];
			$cc = $object['cc'] ?? $activity['cc'] ?? [];
			// Same ownership rule as ingest: only a collection on the
			// actor's own server may stand in for its followers audience.
			$followerCollection = $followersUrl !== null && HttpUrl::sameServer($post->actorId, $followersUrl)
				? $followersUrl
				: rtrim($post->actorId, '/') . '/followers';
			if (!$this->containsPublic($to)
				&& !$this->containsPublic($cc)
				&& !$this->containsAddress($to, $followerCollection)
				&& !$this->containsAddress($cc, $followerCollection)
			) {
				// Direct deliveries can share an inbox path with public posts.
				// Do not infer that every local follower may see a
				// recipient-only message.
				return null;
			}
		}

		return new StreamEventDraft(
			name: $name,
			audience: StreamAudience::Followers,
			actorId: $post->actorId,
			recipientIds: array_values(array_unique($recipientIds)),
			payload: ['status_id' => $post->objectId],
			occurredAt: $occurredAt,
		);
	}

	private function containsPublic(mixed $value): bool
	{
		return $this->containsAddress($value, self::PUBLIC_COLLECTION);
	}

	private function containsAddress(mixed $value, string $address): bool
	{
		$addresses = is_string($value) ? [$value] : $value;
		if (!is_array($addresses)) {
			return false;
		}

		foreach ($addresses as $entry) {
			if ($entry === $address) {
				return true;
			}
		}

		return false;
	}
}
