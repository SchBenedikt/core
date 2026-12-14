<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\RemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteThreadRepository;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\ConversationContext;
use AlohaSocial\Core\Domain\Timeline\ConversationGroup;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;

use function array_key_exists;
use function array_slice;
use function array_values;
use function count;
use function in_array;

/**
 * Groups the visible replies of one feed page under their canonical root.
 *
 * A reply's parent chain is resolved only against locally stored rows — the
 * local post table, delivered remote posts and the fetched thread cache — so
 * grouping never triggers a remote fetch per card. The walk is bounded
 * ({@see MAX_CHAIN_DEPTH} hops) and cycle-safe; a chain that cannot be
 * verified still groups by its topmost known ref but reports
 * `rootVerified = false` and a null context, which the client renders as a
 * neutral placeholder.
 *
 * Visibility of every ancestor is re-checked for the reader, including the
 * moderation and personal domain-hide rules the timeline itself applies: a
 * parent the viewer may not read contributes a placeholder, never its
 * author or text. Chronological order is preserved — each conversation
 * anchors at its newest visible member; non-reply entries are untouched.
 */
final class ConversationGroupingService
{
	/**
	 * How many parent hops one reply may climb. Deeper chains collapse at the
	 * highest resolved ancestor instead of scanning without bound.
	 */
	public const MAX_CHAIN_DEPTH = 8;

	public function __construct(
		private readonly PostRepository $posts,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemoteThreadRepository $threads = null,
		private readonly ?RemotePostAccess $remoteAccess = null,
		private readonly ?ActivityFactory $activities = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?RemoteObjectTombstoneStore $tombstones = null,
		private readonly ?ModerationPolicy $moderation = null,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		private readonly ?Clock $clock = null,
	) {
	}

	/**
	 * @param list<TimelineEntry> $entries one page, newest first
	 *
	 * @return list<array{entry: TimelineEntry, conversation: ?ConversationGroup}>
	 */
	public function group(array $entries, ?string $viewerId): array
	{
		$cache = [];
		$groups = [];
		$chains = [];

		foreach ($entries as $entry) {
			if ($entry->inReplyToId === null) {
				continue;
			}

			$chain = $this->resolveChain($entry, $viewerId, $cache);
			$groups[$chain['rootRef']][] = $entry;
			$chains[$entry->id] = $chain;
		}

		$result = [];
		$emitted = [];
		foreach ($entries as $entry) {
			$chain = $chains[$entry->id] ?? null;
			if ($chain === null) {
				$result[] = ['entry' => $entry, 'conversation' => null];
				continue;
			}

			$rootRef = $chain['rootRef'];
			if (isset($emitted[$rootRef])) {
				// Already rendered inside the group's member list.
				continue;
			}

			$emitted[$rootRef] = true;
			$result[] = [
				'entry' => $entry,
				'conversation' => $this->buildGroup(
					$rootRef,
					$groups[$rootRef],
					$entry,
					$chains,
				),
			];
		}

		return $result;
	}

	/**
	 * The canonical ref of the object an entry displays: a local post id or a
	 * remote object id. Running the ref through the URL mapping keeps every
	 * comparison in one namespace.
	 *
	 * @param array<string, mixed> $cache
	 */
	private function objectRef(TimelineEntry $entry, array &$cache): string
	{
		$cacheKey = 'object:' . $entry->objectId;
		if (!isset($cache[$cacheKey])) {
			$cache[$cacheKey] = $this->activities?->postIdFromUrl($entry->objectId) ?? $entry->objectId;
		}

		return $cache[$cacheKey];
	}

	/**
	 * Walk one reply's parent chain through stored rows only.
	 *
	 * @param array<string, mixed> $cache ref => resolved node or null
	 *
	 * @return array{rootRef: string, verified: bool, context: ?ConversationContext}
	 */
	private function resolveChain(TimelineEntry $entry, ?string $viewerId, array &$cache): array
	{
		$firstRef = $entry->inReplyToId;
		$seen = [$this->objectRef($entry, $cache) => true];
		$ref = $firstRef;
		$top = null;
		$verified = false;

		for ($depth = 0; $depth < self::MAX_CHAIN_DEPTH && $ref !== null; ++$depth) {
			if (isset($seen[$ref])) {
				break;
			}
			$seen[$ref] = true;

			$node = $this->resolve($ref, $viewerId, $cache);
			if ($node === null) {
				break;
			}

			$seen[$node['ref']] = true;
			$top = $node;
			if ($node['parent'] === null) {
				$verified = true;
				break;
			}

			$ref = $node['parent'];
		}

		return [
			'rootRef' => $top['ref'] ?? $firstRef,
			'verified' => $verified,
			'context' => $top !== null && $top['visible'] === true ? $top['context'] : null,
		];
	}

	/**
	 * Resolve one parent ref to a stored node.
	 *
	 * Order matters: our own post URLs map back to local ids first, then a
	 * bare local id, then delivered remote posts, then the fetched thread
	 * cache. Anything else is unknown and ends the chain as a placeholder.
	 *
	 * @param array<string, mixed> $cache
	 *
	 * @return array{ref: string, parent: ?string, visible: bool, context: ?ConversationContext}|null
	 */
	private function resolve(string $ref, ?string $viewerId, array &$cache): ?array
	{
		if (array_key_exists($ref, $cache)) {
			return $cache[$ref];
		}

		$node = $this->resolveLocal($ref, $viewerId)
			?? $this->resolveRemote($ref, $viewerId)
			?? $this->resolveThread($ref, $viewerId);

		$cache[$ref] = $node;

		return $node;
	}

	/**
	 * @return array{ref: string, parent: ?string, visible: bool, context: ?ConversationContext}|null
	 */
	private function resolveLocal(string $ref, ?string $viewerId): ?array
	{
		$localId = $this->activities?->postIdFromUrl($ref) ?? $ref;
		$post = $this->posts->find($localId);
		if (!$post instanceof Post) {
			return null;
		}

		$visible = $this->localVisible($post, $viewerId)
			&& $this->contextAllowed($post->authorId, $viewerId);

		return [
			'ref' => $post->id,
			'parent' => $post->replyParentRef(),
			'visible' => $visible,
			'context' => $visible ? new ConversationContext(
				ref: $post->id,
				authorId: $post->authorId,
				content: $post->content,
				contentWarning: $post->contentWarning,
				visibility: $post->visibility,
				publishedAt: $post->publishedAt,
			) : null,
		];
	}

	/**
	 * @return array{ref: string, parent: ?string, visible: bool, context: ?ConversationContext}|null
	 */
	private function resolveRemote(string $ref, ?string $viewerId): ?array
	{
		$post = $this->remotePosts?->findPostByObjectId($ref);
		if ($post === null) {
			return null;
		}

		$authorId = $post->objectAuthorId ?? $post->actorId;
		// viewerMayRead covers deletion, audience, blocks in both directions
		// and the accepted-follow rule for followers-only content. Without the
		// access service only verified public audiences stay visible.
		$visible = ($this->remoteAccess?->viewerMayRead($post, $viewerId)
			?? $post->audience?->isPubliclyVisible() === true)
			&& $this->contextAllowed($authorId, $viewerId);

		return [
			'ref' => $post->objectId,
			'parent' => $post->inReplyToId,
			'visible' => $visible,
			'context' => $visible ? new ConversationContext(
				ref: $post->objectId,
				authorId: $authorId,
				content: $post->content,
				contentWarning: $post->contentWarning,
				visibility: $post->audience,
				publishedAt: $post->publishedAt,
				kind: 'remote',
			) : null,
		];
	}

	/**
	 * @return array{ref: string, parent: ?string, visible: bool, context: ?ConversationContext}|null
	 */
	private function resolveThread(string $ref, ?string $viewerId): ?array
	{
		$post = $this->threads?->find($ref);
		if ($post === null) {
			return null;
		}

		$now = ($this->clock ?? new SystemClock())->now();
		$visible = $this->remoteAccess?->audienceAllows($post->audience, $post->authorId, $viewerId) === true
			&& $this->tombstones?->isDeleted($post->authorId, $post->objectId, $now) !== true
			&& $this->contextAllowed($post->authorId, $viewerId);

		return [
			'ref' => $post->objectId,
			'parent' => $post->inReplyToId,
			'visible' => $visible,
			'context' => $visible ? new ConversationContext(
				ref: $post->objectId,
				authorId: $post->authorId,
				content: $post->content,
				contentWarning: $post->contentWarning,
				visibility: $post->audience,
				publishedAt: $post->publishedAt,
				kind: 'remote',
			) : null,
		];
	}

	/**
	 * The same read rule as the post detail route: publicly visible posts are
	 * open, the author always reads their own, direct recipients and accepted
	 * local followers read their audience. A deleted post keeps its row for
	 * chain walking but never becomes visible context.
	 */
	private function localVisible(Post $post, ?string $viewerId): bool
	{
		if ($post->isDeleted()) {
			return false;
		}

		if ($post->visibility->isPubliclyVisible()) {
			return true;
		}

		if ($viewerId === null) {
			return false;
		}

		if ($post->authorId === $viewerId) {
			return true;
		}

		if ($post->visibility === Visibility::Direct
			&& in_array($viewerId, $post->recipientIds, true)
		) {
			return true;
		}

		return $post->visibility === Visibility::Followers
			&& $this->relationships?->isLocalFollower($viewerId, $post->authorId) === true;
	}

	/**
	 * The reader-scoped rules a timeline entry already passed: moderation and
	 * personal domain hides apply to context authors exactly as they apply to
	 * cards, so a hidden author's parent can never leak through a group.
	 */
	private function contextAllowed(string $authorId, ?string $viewerId): bool
	{
		if ($this->moderation?->allowsActor($authorId) === false) {
			return false;
		}

		if ($viewerId === null || $this->hiddenDomains === null) {
			return true;
		}

		return !DomainHides::actorIsHidden($this->hiddenDomains->domainsFor($viewerId), $authorId);
	}

	/**
	 * @param array<string, array{rootRef:string,verified:bool,context:?ConversationContext}> $chains by entry id
	 * @param array<string, mixed>                                                                        $cache
	 * @param list<TimelineEntry>                                                                         $members
	 */
	private function buildGroup(
		string $rootRef,
		array $members,
		TimelineEntry $anchor,
		array $chains,
	): ConversationGroup {
		// The anchor is the newest member; it stays a normal feed row and the
		// rest of the conversation nests inside its payload.
		$members = array_values(array_filter(
			$members,
			static fn (TimelineEntry $member): bool => $member->id !== $anchor->id,
		));

		$anchorChain = $chains[$anchor->id];
		$participants = [];
		foreach ($members as $member) {
			foreach ($this->participantIds($member) as $authorId) {
				$participants[$authorId] = true;
			}
		}
		foreach ($this->participantIds($anchor) as $authorId) {
			$participants[$authorId] = true;
		}

		$context = $anchorChain['context'];
		if ($context !== null) {
			$participants[$context->authorId] = true;
		}

		$shown = array_slice($members, 0, ConversationGroup::MAX_REPLIES);

		return new ConversationGroup(
			rootRef: $rootRef,
			rootVerified: $anchorChain['verified'],
			root: $context,
			members: $shown,
			participants: array_values(array_keys($participants)),
			collapsedCount: count($members) - count($shown),
		);
	}

	/**
	 * The authors an entry puts into the conversation: the displayed content
	 * author plus the booster when the entry is a boost.
	 *
	 * @return list<string>
	 */
	private function participantIds(TimelineEntry $entry): array
	{
		$ids = [$entry->objectAuthorId ?? $entry->authorId];
		if ($entry->boostedBy !== null && !in_array($entry->boostedBy, $ids, true)) {
			$ids[] = $entry->boostedBy;
		}

		return $ids;
	}
}
