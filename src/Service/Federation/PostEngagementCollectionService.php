<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\OrderedCollection;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\PostEngagementService;
use AlohaSocial\Core\Service\PostService;

use function array_map;
use function in_array;
use function is_array;
use function is_string;
use function trim;

/**
 * The per-post engagement collections an AP peer fetches.
 *
 * `GET /@{handle}/{token}/replies|likes|shares` answers an
 * `OrderedCollection` root or an `OrderedCollectionPage` in the same
 * cursor dialect the REST collections use (`limit`, `before`,
 * `before_id`). Membership is exactly what the REST collections serve —
 * observed engagement only, never a peer-reported total — projected into
 * ActivityStreams ids: reply items are the replies' note ids, member items
 * are the actors' canonical actor ids.
 *
 * Privacy is fail-closed like the detail read: the `{handle}` path segment
 * must name the post's author and the post must be visible to the viewer,
 * so a restricted parent or member answers not-found or is skipped rather
 * than confirming what the reader could not open.
 */
final class PostEngagementCollectionService
{
	/**
	 * What each collection lists, stated inside the document so a peer does
	 * not have to guess whether `totalItems`-less membership is complete.
	 */
	private const SUMMARIES = [
		'replies' => 'Direct replies to this post served by this instance, newest first.',
		'likes' => 'Accounts this instance observed liking this post; peer-reported totals are not enumerated.',
		'shares' => 'Accounts this instance observed sharing this post; peer-reported totals are not enumerated.',
	];

	public function __construct(
		private readonly PostService $posts,
		private readonly PostEngagementService $engagement,
		private readonly ActivityFactory $activities,
		private readonly ?LocalRelationshipService $relationships = null,
	) {
	}

	/**
	 * The root document when `$page` is false, otherwise one cursor page.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws PostNotFoundException when the post is missing, hidden from the
	 *                              viewer or not authored by `{handle}`
	 * @throws InvalidCursorException   when the cursor is malformed
	 * @throws ConfigurationException   when the instance URL is not configured
	 */
	public function collection(
		string $handle,
		string $token,
		string $kind,
		?string $viewerId,
		bool $page,
		int $limit,
		?string $before,
		?string $beforeId,
	): array {
		$handle = trim($handle);
		$token = trim($token);

		if (!in_array($kind, ['replies', 'likes', 'shares'], true)) {
			throw new PostNotFoundException($token);
		}

		$post = $this->posts->getVisible($token, $viewerId);
		if ($post->authorId !== $handle) {
			// The collection id is author-scoped: a post that exists under a
			// different actor's path is simply not there.
			throw new PostNotFoundException($token);
		}

		$limit = OrderedCollection::clampLimit($limit);
		$id = match ($kind) {
			'replies' => $this->activities->postRepliesId($post->authorId, $post->id),
			'likes' => $this->activities->postLikesId($post->authorId, $post->id),
			default => $this->activities->postSharesId($post->authorId, $post->id),
		};
		$summary = self::SUMMARIES[$kind];

		if (!$page) {
			return OrderedCollection::cursorRoot($id, $limit, $summary);
		}

		$result = match ($kind) {
			'replies' => $this->repliesPage($post, $viewerId, $limit, $before, $beforeId),
			'likes' => $this->memberPage($this->engagement->likesForPost($post->id, $viewerId, $limit, $before, $beforeId)),
			default => $this->memberPage($this->engagement->boostsForPost($post->id, $viewerId, $limit, $before, $beforeId)),
		};

		return OrderedCollection::cursorPage(
			$id,
			OrderedCollection::cursorUrl($id, $before, $beforeId, $limit),
			$result['has_more']
				? OrderedCollection::cursorUrl($id, $result['next_before'], $result['next_before_id'], $limit)
				: null,
			$result['items'],
			$summary,
		);
	}

	/**
	 * @return array{items: list<string>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 */
	private function repliesPage(
		Post $post,
		?string $viewerId,
		int $limit,
		?string $before,
		?string $beforeId,
	): array {
		$page = $this->posts->replies($post->id, $limit, $viewerId, $before, $beforeId);

		return [
			'items' => array_map(
				fn (Post $reply): string => $this->activities->noteId($reply),
				$page['replies'],
			),
			'has_more' => $page['has_more'],
			'next_before' => $page['next_before'],
			'next_before_id' => $page['next_before_id'],
		];
	}

	/**
	 * @param array{members: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string} $page
	 *
	 * @return array{items: list<string>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 */
	private function memberPage(array $page): array
	{
		return [
			'items' => array_map(
				fn (array $member): string => $this->actorIdFor($member),
				$page['members'],
			),
			'has_more' => $page['has_more'],
			'next_before' => $page['next_before'],
			'next_before_id' => $page['next_before_id'],
		];
	}

	/**
	 * The canonical actor id of one member entry.
	 *
	 * Member accounts carry the member key as `id`: a local user id for
	 * home accounts, an actor URL for remote ones. Local ids go through the
	 * same `actorId()` every other document uses; remote ids are already
	 * canonical.
	 *
	 * @param array<string, mixed> $member
	 */
	private function actorIdFor(array $member): string
	{
		$account = $member['account'] ?? null;
		$id = is_array($account) && is_string($account['id'] ?? null) ? $account['id'] : '';

		if ($this->relationships?->hasLocalActor($id) === true) {
			return $this->activities->actorId($id);
		}

		return $id;
	}
}
