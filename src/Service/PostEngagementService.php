<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function array_key_last;
use function array_map;
use function array_shift;
use function basename;
use function count;
use function is_array;
use function parse_url;
use function rawurldecode;
use function strcmp;
use function trim;

/**
 * Per-post engagement collections: who liked, boosted and quoted a post.
 *
 * Every collection merges the local store with the remote rows this instance
 * observed, because a like on a local post can arrive as a federated reaction
 * and a boost of a remote post can arrive as a stored Announce. Each source
 * pages by the same (time, member) keyset, so the merge is a bounded k-way
 * walk rather than a full scan.
 *
 * Privacy is fail-closed and matches the post detail read: a collection of a
 * post the viewer may not see answers not-found, and quote members pass the
 * same per-viewer check as replies. Member lists name accounts only — remote
 * peer-reported totals are never enumerated because they are not stored.
 */
final class PostEngagementService
{
	/**
	 * Total source rows one request may inspect while filling a page. Quote
	 * members need a per-viewer check, so the scan stays bounded; the
	 * continuation cursor lets a client page through long hidden runs.
	 */
	private const SCAN_LIMIT = 200;

	/** Rows fetched per source per round. */
	private const BATCH = 50;

	public function __construct(
		private readonly PostService $posts,
		private readonly PostRepository $postRepository,
		private readonly ?FavouriteRepository $favourites = null,
		private readonly ?BoostRepository $boosts = null,
		private readonly ?ReactionRepository $reactions = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemotePostAccess $remoteAccess = null,
		private readonly ?ActivityFactory $activities = null,
		private readonly ?LocalAccountService $accounts = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?MediaService $media = null,
		private readonly ?AiContentService $aiContent = null,
	) {
	}

	/**
	 * Accounts that favourited or liked a local post, newest first.
	 *
	 * Local favourites and inbound federated likes merge into one member
	 * list; emoji reactions are a different kind and never appear here.
	 *
	 * @return array{members: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the post is missing or hidden from the viewer
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function likesForPost(string $postId, ?string $viewerId, int $limit, ?string $before, ?string $beforeId): array
	{
		$post = $this->posts->getVisible($postId, $viewerId);
		$cursor = $this->cursor($before, $beforeId);

		$sources = [];
		if ($this->favourites !== null) {
			$favourites = $this->favourites;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (Favourite $favourite): array => [
						'at' => $favourite->createdAt,
						'key' => $favourite->userId,
					],
					$favourites->forPost($post->id, $count, $at),
				),
			);
		}
		if ($this->reactions !== null) {
			$reactions = $this->reactions;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (Reaction $reaction): array => [
						'at' => $reaction->createdAt,
						'key' => $reaction->subjectId,
					],
					$reactions->likesForPost($post->id, $count, $at),
				),
			);
		}

		return $this->memberPage($sources, $limit, $cursor, $viewerId);
	}

	/**
	 * Accounts that boosted a local post, newest first.
	 *
	 * Local boosts and remote actors' stored Announce rows of this post merge
	 * into one account-level collection; a retransmitted Announce counts once
	 * because the repository keeps only each actor's newest row.
	 *
	 * @return array{members: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the post is missing or hidden from the viewer
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function boostsForPost(string $postId, ?string $viewerId, int $limit, ?string $before, ?string $beforeId): array
	{
		$post = $this->posts->getVisible($postId, $viewerId);
		$cursor = $this->cursor($before, $beforeId);
		$objectId = $this->activities?->noteIdFor($post->id);

		$sources = [];
		if ($this->boosts !== null) {
			$boosts = $this->boosts;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (Boost $boost): array => [
						'at' => $boost->createdAt,
						'key' => $boost->userId,
					],
					$boosts->forPostPage($post->id, $count, $at),
				),
			);
		}
		if ($objectId !== null && $this->remotePosts !== null) {
			$remotePosts = $this->remotePosts;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (RemotePost $remote): array => [
						'at' => $remote->publishedAt,
						'key' => $remote->actorId,
					],
					$remotePosts->boostsForObjectPage($objectId, $count, $at),
				),
			);
		}

		return $this->memberPage($sources, $limit, $cursor, $viewerId);
	}

	/**
	 * Local and remote posts quoting a local post, newest first.
	 *
	 * Only accepted quotes are listed and every member passes the same
	 * per-viewer check as the replies collection, so a restricted quote never
	 * confirms its existence.
	 *
	 * @return array{posts: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the post is missing or hidden from the viewer
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function quotesForPost(string $postId, ?string $viewerId, int $limit, ?string $before, ?string $beforeId): array
	{
		$post = $this->posts->getVisible($postId, $viewerId);
		$cursor = $this->cursor($before, $beforeId);
		$objectId = $this->activities?->noteIdFor($post->id);

		$sources = [];
		if ($objectId !== null) {
			$repository = $this->postRepository;
			$sources[] = $this->postSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (Post $quote): array => [
						'at' => $quote->publishedAt,
						'key' => $quote->id,
						'post' => $quote,
					],
					$repository->quotesFor($objectId, $count, $at),
				),
			);
			if ($this->remotePosts !== null) {
				$remotePosts = $this->remotePosts;
				$sources[] = $this->postSource(
					static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
						static fn (RemotePost $quote): array => [
							'at' => $quote->publishedAt,
							'key' => $quote->objectId,
							'remote' => $quote,
						],
						$remotePosts->quotesForObject($objectId, $count, $at),
					),
				);
			}
		}

		return $this->postPage($sources, $limit, $cursor, $viewerId);
	}

	/**
	 * Stored likes of a remote object, newest first.
	 *
	 * Only reactions this instance observed are listed: local accounts'
	 * outbound likes on the object. Remote actors' likes on remote objects are
	 * not stored anywhere, so they cannot be enumerated — the collection is
	 * the observed subset, not the peer's reported total.
	 *
	 * @return array{members: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the object is unknown or hidden from the viewer
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function likesForRemotePost(string $objectId, ?string $viewerId, int $limit, ?string $before, ?string $beforeId): array
	{
		$this->requireReadableRemote($objectId, $viewerId);
		$cursor = $this->cursor($before, $beforeId);

		$sources = [];
		if ($this->reactions !== null) {
			$reactions = $this->reactions;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (Reaction $reaction): array => [
						'at' => $reaction->createdAt,
						'key' => $reaction->subjectId,
					],
					$reactions->forObject(ReactionDirection::Out, $objectId, ReactionKind::Like, $count, $at),
				),
			);
		}

		return $this->memberPage($sources, $limit, $cursor, $viewerId);
	}

	/**
	 * Stored boosts of a remote object, newest first.
	 *
	 * Local accounts' outbound boosts merge with remote actors' stored
	 * Announce rows; both are observed engagement, disjoint by actor.
	 *
	 * @return array{members: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the object is unknown or hidden from the viewer
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function boostsForRemotePost(string $objectId, ?string $viewerId, int $limit, ?string $before, ?string $beforeId): array
	{
		$this->requireReadableRemote($objectId, $viewerId);
		$cursor = $this->cursor($before, $beforeId);

		$sources = [];
		if ($this->reactions !== null) {
			$reactions = $this->reactions;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (Reaction $reaction): array => [
						'at' => $reaction->createdAt,
						'key' => $reaction->subjectId,
					],
					$reactions->forObject(ReactionDirection::Out, $objectId, ReactionKind::Boost, $count, $at),
				),
			);
		}
		if ($this->remotePosts !== null) {
			$remotePosts = $this->remotePosts;
			$sources[] = $this->memberSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (RemotePost $remote): array => [
						'at' => $remote->publishedAt,
						'key' => $remote->actorId,
					],
					$remotePosts->boostsForObjectPage($objectId, $count, $at),
				),
			);
		}

		return $this->memberPage($sources, $limit, $cursor, $viewerId);
	}

	/**
	 * Local and remote posts quoting a remote object, newest first.
	 *
	 * A local account can quote a remote object, so the local store merges
	 * with the stored remote quotes; every member passes the same per-viewer
	 * rule as the remote post itself.
	 *
	 * @return array{posts: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the object is unknown or hidden from the viewer
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function quotesForRemotePost(string $objectId, ?string $viewerId, int $limit, ?string $before, ?string $beforeId): array
	{
		$this->requireReadableRemote($objectId, $viewerId);
		$cursor = $this->cursor($before, $beforeId);

		$sources = [];
		$repository = $this->postRepository;
		$sources[] = $this->postSource(
			static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
				static fn (Post $quote): array => [
					'at' => $quote->publishedAt,
					'key' => $quote->id,
					'post' => $quote,
				],
				$repository->quotesFor($objectId, $count, $at),
			),
		);
		if ($this->remotePosts !== null) {
			$remotePosts = $this->remotePosts;
			$sources[] = $this->postSource(
				static fn (DateTimeImmutable|TimelineCursor|null $at, int $count): array => array_map(
					static fn (RemotePost $quote): array => [
						'at' => $quote->publishedAt,
						'key' => $quote->objectId,
						'remote' => $quote,
					],
					$remotePosts->quotesForObject($objectId, $count, $at),
				),
			);
		}

		return $this->postPage($sources, $limit, $cursor, $viewerId);
	}

	/**
	 * @throws PostNotFoundException
	 */
	private function requireReadableRemote(string $objectId, ?string $viewerId): void
	{
		$post = $this->remotePosts?->findPostByObjectId($objectId);
		if ($post === null
			|| $this->remoteAccess === null
			|| !$this->remoteAccess->viewerMayRead($post, $viewerId)
		) {
			throw new PostNotFoundException($objectId);
		}
	}

	/**
	 * @param callable(DateTimeImmutable|TimelineCursor|null, int): list<array{at: DateTimeImmutable, key: string}> $fetch
	 *
	 * @return array{fetch: callable, buffer: list<array<string, mixed>>, fetchBefore: DateTimeImmutable|TimelineCursor|null, done: bool}
	 */
	private function memberSource(callable $fetch): array
	{
		return ['fetch' => $fetch, 'buffer' => [], 'fetchBefore' => null, 'done' => false];
	}

	/**
	 * @param callable(DateTimeImmutable|TimelineCursor|null, int): list<array{at: DateTimeImmutable, key: string, post?: Post, remote?: RemotePost}> $fetch
	 *
	 * @return array{fetch: callable, buffer: list<array<string, mixed>>, fetchBefore: DateTimeImmutable|TimelineCursor|null, done: bool}
	 */
	private function postSource(callable $fetch): array
	{
		return ['fetch' => $fetch, 'buffer' => [], 'fetchBefore' => null, 'done' => false];
	}

	/**
	 * Merges member sources into one account page.
	 *
	 * @param list<array{fetch: callable, buffer: list<array<string, mixed>>, fetchBefore: DateTimeImmutable|TimelineCursor|null, done: bool}> $sources
	 * @param DateTimeImmutable|TimelineCursor|null $cursor
	 *
	 * @return array{members: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 */
	private function memberPage(array $sources, int $limit, DateTimeImmutable|TimelineCursor|null $cursor, ?string $viewerId): array
	{
		$walk = $this->walk($sources, $cursor, $limit, static fn (array $row): bool => true);

		$members = [];
		$seen = [];
		$last = null;
		foreach ($walk['rows'] as $row) {
			if (count($members) >= $limit) {
				break;
			}
			$key = $row['key'];
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$members[] = [
				'account' => $this->memberAccount($key, $viewerId),
				'at' => Time::format($row['at']),
			];
			$last = ['at' => $row['at'], 'key' => $key];
		}

		return $this->pageResult($members, $walk, $last ?? $walk['last']);
	}

	/**
	 * Merges post sources into one quote page, applying the per-viewer check
	 * to every candidate like the replies collection does.
	 *
	 * @param list<array{fetch: callable, buffer: list<array<string, mixed>>, fetchBefore: DateTimeImmutable|TimelineCursor|null, done: bool}> $sources
	 * @param DateTimeImmutable|TimelineCursor|null $cursor
	 *
	 * @return array{posts: list<array<string, mixed>>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 */
	private function postPage(array $sources, int $limit, DateTimeImmutable|TimelineCursor|null $cursor, ?string $viewerId): array
	{
		$walk = $this->walk($sources, $cursor, $limit, function (array $row) use ($viewerId): bool {
			if (isset($row['post'])) {
				try {
					$this->posts->getVisible($row['post']->id, $viewerId);
				} catch (PostNotFoundException) {
					return false;
				}

				return true;
			}

			$remote = $row['remote'] ?? null;

			return $remote instanceof RemotePost
				&& $this->remoteAccess !== null
				&& $this->remoteAccess->viewerMayRead($remote, $viewerId);
		});

		$posts = [];
		$last = null;
		foreach ($walk['rows'] as $row) {
			if (count($posts) >= $limit) {
				break;
			}
			if (isset($row['post'])) {
				$posts[] = $this->media === null
					? $this->decorate($row['post'])
					: $this->media->presentPost($row['post'], $viewerId);
				$last = ['at' => $row['at'], 'key' => $row['key']];
			} elseif (($row['remote'] ?? null) instanceof RemotePost) {
				$posts[] = $row['remote']->toArray();
				$last = ['at' => $row['at'], 'key' => $row['key']];
			}
		}

		return $this->pageResult($posts, $walk, $last ?? $walk['last'], 'posts');
	}

	/**
	 * Bounded k-way merge over the sources.
	 *
	 * Each source pages by (time DESC, key DESC); the walk consumes the
	 * globally greatest buffered head until `limit + 1` rows were accepted,
	 * the sources are exhausted, or {@see SCAN_LIMIT} rows were inspected.
	 * The continuation cursor is the last consumed row's position: every row
	 * still buffered sorts before it, so the next page refetches — never
	 * skips — the unconsumed tail.
	 *
	 * @param list<array{fetch: callable, buffer: list<array<string, mixed>>, fetchBefore: DateTimeImmutable|TimelineCursor|null, done: bool}> $sources
	 * @param DateTimeImmutable|TimelineCursor|null $cursor
	 * @param callable(array<string, mixed>): bool $accept
	 *
	 * @return array{rows: list<array<string, mixed>>, last: ?array{at: DateTimeImmutable, key: string}, more: bool}
	 */
	private function walk(array $sources, DateTimeImmutable|TimelineCursor|null $cursor, int $limit, callable $accept): array
	{
		foreach ($sources as &$source) {
			$source['fetchBefore'] = $cursor;
		}
		unset($source);

		$accepted = [];
		$last = null;
		$scanned = 0;

		while (count($accepted) <= $limit && $scanned < self::SCAN_LIMIT) {
			$best = null;
			foreach ($sources as $index => $source) {
				if ($source['buffer'] === [] && !$source['done']) {
					$batch = ($source['fetch'])($source['fetchBefore'], self::BATCH);
					if ($batch === []) {
						$sources[$index]['done'] = true;
					} else {
						$sources[$index]['buffer'] = $batch;
						$tail = $batch[array_key_last($batch)];
						$sources[$index]['fetchBefore'] = new TimelineCursor($tail['at'], $tail['key']);
					}
				}

				if ($sources[$index]['buffer'] === []) {
					continue;
				}

				$head = $sources[$index]['buffer'][0];
				if ($best === null || $this->after($head, $sources[$best]['buffer'][0])) {
					$best = $index;
				}
			}

			if ($best === null) {
				break;
			}

			$row = array_shift($sources[$best]['buffer']);
			$scanned++;
			$last = ['at' => $row['at'], 'key' => $row['key']];

			if ($accept($row)) {
				$accepted[] = $row;
			}
		}

		$more = false;
		foreach ($sources as $source) {
			if (!$source['done'] || $source['buffer'] !== []) {
				$more = true;
				break;
			}
		}

		return ['rows' => $accepted, 'last' => $last, 'more' => $more || $scanned >= self::SCAN_LIMIT];
	}

	/**
	 * Whether `$a` sorts before `$b` in the (time DESC, key DESC) order —
	 * true when `$a` is the greater head and must be consumed first.
	 *
	 * @param array{at: DateTimeImmutable, key: string} $a
	 * @param array{at: DateTimeImmutable, key: string} $b
	 */
	private function after(array $a, array $b): bool
	{
		$byTime = $b['at'] <=> $a['at'];

		return $byTime !== 0 ? $byTime < 0 : strcmp($b['key'], $a['key']) < 0;
	}

	/**
	 * The page envelope. The continuation cursor is the last emitted row —
	 * never the last consumed one — so accepted rows the page could not show
	 * (the lookahead row, a deduplicated member, a filtered quote) sort after
	 * it and are refetched, never skipped. When nothing was emitted the walk's
	 * last consumed row keeps a fully filtered scan making progress.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @param array{rows: list<array<string, mixed>>, last: ?array{at: DateTimeImmutable, key: string}, more: bool} $walk
	 * @param array{at: DateTimeImmutable, key: string}|null $cursor
	 *
	 * @return array<string, mixed>
	 */
	private function pageResult(array $rows, array $walk, ?array $cursor, string $key = 'members'): array
	{
		$hasMore = $walk['more'] || count($walk['rows']) > count($rows);

		return [
			$key => $rows,
			'has_more' => $hasMore,
			'next_before' => $hasMore && $cursor !== null ? Time::format($cursor['at']) : null,
			'next_before_id' => $hasMore ? $cursor['key'] ?? null : null,
		];
	}

	/**
	 * The neutral account entry for one member id.
	 *
	 * Local members get the shared profile shape; remote actors get the
	 * minimal honest entry — id, handle derived from the actor URL and the
	 * actor URL itself. Peer-reported counts are never fabricated.
	 *
	 * @return array<string, mixed>
	 */
	private function memberAccount(string $id, ?string $viewerId): array
	{
		if ($this->relationships?->hasLocalActor($id) === true && $this->accounts !== null) {
			try {
				return $this->accounts->profile($id, $viewerId);
			} catch (\Throwable) {
				// A missing profile must not fail the whole collection; the
				// minimal entry below still names the actor honestly.
			}
		}

		$handle = $this->remoteHandle($id);

		return [
			'id' => $id,
			'handle' => $handle,
			'display_name' => $handle,
			'url' => $id,
			'relationship' => null,
		];
	}

	/**
	 * The plain post row plus the AI-content label the media path adds.
	 *
	 * @return array<string, mixed>
	 */
	private function decorate(Post $post): array
	{
		$row = $post->toArray();
		$row['ai_generated'] = $this->aiContent?->isAiGenerated($post->content) ?? false;

		return $row;
	}

	private function remoteHandle(string $actorId): string
	{
		$parts = parse_url($actorId);
		$host = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '';
		$path = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : '';
		$username = $path === '' ? $host : basename($path);
		$username = trim(rawurldecode($username), '@/');
		if ($username === '') {
			$username = $actorId;
		}

		return $host === '' ? $username : $username . '@' . $host;
	}

	/**
	 * @throws InvalidCursorException
	 */
	private function cursor(?string $before, ?string $beforeId): DateTimeImmutable|TimelineCursor|null
	{
		if ($before === null || trim($before) === '') {
			if ($beforeId !== null && trim($beforeId) !== '') {
				throw new InvalidCursorException($beforeId);
			}

			return null;
		}

		try {
			$timestamp = Time::parse(trim($before));
			if ($beforeId === null || trim($beforeId) === '') {
				return $timestamp;
			}

			return new TimelineCursor($timestamp, trim($beforeId));
		} catch (\InvalidArgumentException) {
			throw new InvalidCursorException($before);
		}
	}
}
