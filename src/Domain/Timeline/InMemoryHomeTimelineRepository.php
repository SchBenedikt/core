<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use DateTimeImmutable;

use function array_fill_keys;
use function array_filter;
use function array_slice;
use function array_values;
use function in_array;
use function strcmp;
use function usort;

/**
 * The combined timeline in memory, for tests and the reference assembly.
 *
 * It reads both repositories whole, applies the canonical per-object
 * representative rule to the complete eligible set and only then applies the
 * cursor and the limit. Deduplicating after the slice would let a boost on
 * one page and its original on a later page both render; deciding over the
 * whole set keeps the answer identical on every page.
 */
final class InMemoryHomeTimelineRepository implements HomeTimelineRepository
{
	private const UNBOUNDED = PHP_INT_MAX;

	public function __construct(
		private readonly PostRepository $posts,
		private readonly RemotePostRepository $remotePosts,
		private readonly FollowingRepository $following,
		private readonly BlockRepository $blocks,
		private readonly ?MuteRepository $mutes = null,
		private readonly ?Clock $clock = null,
		private readonly ?BoostRepository $boosts = null,
		private readonly ?AccountListRepository $lists = null,
	) {
	}

	public function forUser(
		string $localUserId,
		int $limit,
		DateTimeImmutable|TimelineCursor|null $before = null,
		bool $hideReplies = false,
		bool $hideBoosts = false,
		array $visibleLocalAuthorIds = [],
	): array {
		$entries = [];
		$muted = array_fill_keys(
			$this->mutes?->actorIds($localUserId, ($this->clock ?? new SystemClock())->now()) ?? [],
			true,
		);
		// Authors the followed-author merge will surface as originals anyway:
		// their posts are guaranteed visible, so a boost of one is redundant
		// no matter where the original lands in the pagination order.
		$visibleAuthors = array_fill_keys($visibleLocalAuthorIds, true);

		foreach ($this->posts->ownTimeline($localUserId, self::UNBOUNDED) as $post) {
			if ($hideReplies && $post->replyParentRef() !== null) {
				continue;
			}
			if (isset($muted[$post->authorId])) {
				continue;
			}

			$entries[] = TimelineEntry::fromPost($post);
		}

		$blocked = array_fill_keys($this->blocks->actorIds($localUserId), true);
		// Exclusive lists hide their remote members from the owner's home
		// timeline, matching the local-member rule in
		// LocalFollowHomeTimelineRepository.
		$exclusive = array_fill_keys($this->lists?->exclusiveActorIds($localUserId) ?? [], true);
		$boostEntries = $hideBoosts ? [] : ($this->boosts?->timelineForUsers([$localUserId], self::UNBOUNDED) ?? []);
		foreach ($boostEntries as $boost) {
			$post = $this->posts->find($boost->postId);
			if ($post === null
				|| $post->isDeleted()
				|| $post->archivedAt !== null
				|| !in_array($post->visibility, [Visibility::Public, Visibility::Unlisted], true)
				|| ($hideReplies && $post->replyParentRef() !== null)
				|| isset($blocked[$post->authorId])
				|| isset($muted[$post->authorId])
				|| isset($visibleAuthors[$post->authorId])
			) {
				continue;
			}

			$entries[] = new TimelineEntry(
				id: $boost->id,
				authorId: $boost->userId,
				objectId: $post->id,
				objectAuthorId: $post->authorId,
				content: $post->content,
				contentWarning: $post->contentWarning,
				publishedAt: $boost->createdAt,
				visibility: $post->visibility,
				boostedBy: $boost->userId,
				inReplyToId: $post->replyParentRef(),
				language: $post->language,
			);
		}

		foreach ($this->remotePosts->timelineForActors(
			$this->following->actorIds($localUserId),
			self::UNBOUNDED,
		) as $post) {
			if (($hideReplies && $post->inReplyToId !== null)
				|| ($hideBoosts && $post->kind === RemotePostKind::Boost)
			) {
				continue;
			}
			if (isset($blocked[$post->actorId]) || isset($muted[$post->actorId])
				|| isset($exclusive[$post->actorId])
			) {
				continue;
			}

			// A boost can carry content by somebody other than the booster;
			// blocking or muting that author must hide the boosted content too.
			if ($post->objectAuthorId !== null
				&& (isset($blocked[$post->objectAuthorId]) || isset($muted[$post->objectAuthorId])
					|| isset($exclusive[$post->objectAuthorId]))
			) {
				continue;
			}

			$entries[] = $this->fromRemotePost($post);
		}

		usort($entries, static function (TimelineEntry $a, TimelineEntry $b): int {
			$byTime = $b->publishedAt <=> $a->publishedAt;

			return $byTime !== 0 ? $byTime : strcmp($b->id, $a->id);
		});

		$entries = TimelineEntryDeduplicator::canonicalize($entries);

		// The cursor is applied only after canonicalization: suppression must
		// see the whole eligible timeline, not the window behind the cursor,
		// or a boost whose original sits on a later page would reappear.
		if ($before !== null) {
			$cursorTime = $before instanceof TimelineCursor ? $before->publishedAt : $before;
			$cursorId = $before instanceof TimelineCursor ? $before->id : null;
			$entries = array_values(array_filter(
				$entries,
				static function (TimelineEntry $entry) use ($cursorTime, $cursorId): bool {
					if ($entry->publishedAt > $cursorTime) {
						return false;
					}
					if ($entry->publishedAt < $cursorTime) {
						return true;
					}

					return $cursorId !== null && strcmp($entry->id, $cursorId) < 0;
				},
			));
		}

		return array_slice($entries, 0, max(1, $limit));
	}

	private function fromRemotePost(RemotePost $post): TimelineEntry
	{
		return new TimelineEntry(
			id: $post->activityId,
			authorId: $post->actorId,
			objectId: $post->objectId,
			objectAuthorId: $post->objectAuthorId,
			content: $post->content,
			contentWarning: $post->contentWarning,
			publishedAt: $post->publishedAt,
			boostedBy: $post->kind === RemotePostKind::Boost ? $post->actorId : null,
			inReplyToId: $post->inReplyToId,
			source: 'remote',
			language: $post->metadata?->language,
		);
	}
}
