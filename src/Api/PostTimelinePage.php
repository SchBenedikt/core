<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\Time;

/** Builds cursor metadata after applying reader-specific presentation filters. */
final class PostTimelinePage
{
	/**
	 * Total source posts one request may scan while filling a page. Reader
	 * filters can hide most of a batch, so a single fetch is not enough — but
	 * the scan stays bounded so a hostile filter set cannot turn one page
	 * request into an unbounded read. Handlers pass the configured
	 * `timeline.page_scan_limit` budget; this constant is the default.
	 */
	public const SCAN_LIMIT = 200;

	/**
	 * Fetches batches until the presented page reaches the limit, the source
	 * is exhausted, or `scanLimit` posts were inspected. Each fetch asks for
	 * at most the rows the budget still allows, so the scan never exceeds it.
	 *
	 * Rows may mix local `Post` and federated `RemotePost` objects; the
	 * cursor position is the row's published time plus its timeline key —
	 * the post id for a local row, the activity id for a remote one.
	 *
	 * @param callable(?string, ?string, int): list<Post|RemotePost>  $fetch
	 * @param callable(list<Post|RemotePost>): list<array<string, mixed>> $present
	 *
	 * @return array{source: list<Post|RemotePost>, presented: list<array<string, mixed>>, more: bool}
	 */
	public static function collect(
		int $limit,
		int $batchSize,
		callable $fetch,
		callable $present,
		?string $before,
		?string $beforeId,
		int $scanLimit = self::SCAN_LIMIT,
	): array {
		$source = [];
		$presented = [];
		$cursorBefore = $before;
		$cursorId = $beforeId;
		$more = false;

		while (count($presented) < $limit && count($source) < $scanLimit) {
			$requested = min($batchSize, $scanLimit - count($source));
			$batch = $fetch($cursorBefore, $cursorId, $requested);
			if ($batch === []) {
				$more = false;
				break;
			}

			foreach ($batch as $post) {
				$source[] = $post;
			}
			foreach ($present($batch) as $row) {
				$presented[] = $row;
			}

			$last = $batch[array_key_last($batch)];
			$cursorBefore = Time::format($last->publishedAt);
			$cursorId = self::key($last);
			$more = count($batch) === $requested;
			if (!$more) {
				break;
			}
		}

		return ['source' => $source, 'presented' => $presented, 'more' => $more];
	}

	/**
	 * The anonymous presentation of a possibly mixed page: local posts keep
	 * their media projection, remote rows are the stored document marked
	 * with their source. Order is preserved.
	 *
	 * @param list<Post|RemotePost> $posts
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function presentRows(?MediaService $media, array $posts, ?AiContentService $aiContent = null): array
	{
		$local = [];
		$remote = [];
		foreach ($posts as $post) {
			if ($post instanceof Post) {
				$local[] = $post;
			} else {
				$remote[] = $post;
			}
		}

		$localRows = $media === null
			? array_map(static fn (Post $post): array => $post->toArray() + ['source' => 'local'], $local)
			: array_map(
				static fn (array $row): array => $row + ['source' => 'local'],
				$media->presentPosts($local),
			);
		$remoteRows = array_map(
			static fn (RemotePost $post): array => $post->toArray() + ['id' => $post->activityId, 'source' => 'remote'],
			$remote,
		);

		$rows = [];
		$localAt = 0;
		$remoteAt = 0;
		foreach ($posts as $post) {
			$row = $post instanceof Post ? $localRows[$localAt++] : $remoteRows[$remoteAt++];
			$row['ai_generated'] = $aiContent?->isAiGenerated($post->content) ?? false;
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @param list<Post|RemotePost> $sourcePosts
	 * @param list<array<string, mixed>> $presentedPosts
	 * @param array<string, mixed>       $metadata
	 * @param string|null                $cursorTag filter fingerprint wrapped
	 *        into `next_before_id` so a mid-pagination preference change
	 *        resets the reader instead of mixing filter generations
	 */
	public static function response(array $sourcePosts, array $presentedPosts, int $limit, bool $moreAvailable, array $metadata = [], ?string $cursorTag = null): Response
	{
		$posts = array_slice($presentedPosts, 0, $limit);
		$hasMore = count($presentedPosts) > $limit || $moreAvailable;
		$cursorPost = null;

		if ($hasMore && count($presentedPosts) > $limit) {
			$lastVisibleId = $posts[array_key_last($posts)]['id'] ?? null;
			foreach ($sourcePosts as $sourcePost) {
				if (self::key($sourcePost) === $lastVisibleId) {
					$cursorPost = $sourcePost;
					break;
				}
			}
		}

		if ($hasMore && $cursorPost === null && $sourcePosts !== []) {
			$cursorPost = $sourcePosts[array_key_last($sourcePosts)];
		}

		$nextId = $cursorPost instanceof Post || $cursorPost instanceof RemotePost
			? self::key($cursorPost)
			: null;
		if ($nextId !== null && $cursorTag !== null) {
			$nextId = FeedCursorVersion::wrap($nextId, $cursorTag);
		}

		return Response::json($metadata + [
			'posts' => $posts,
			'has_more' => $hasMore,
			'next_before' => $cursorPost instanceof Post || $cursorPost instanceof RemotePost
				? Time::format($cursorPost->publishedAt)
				: null,
			'next_before_id' => $nextId,
		]);
	}

	/**
	 * The timeline ordering key of a row: the local id or the remote
	 * activity id, whichever namespace the row belongs to.
	 */
	private static function key(Post|RemotePost $post): string
	{
		return $post instanceof Post ? $post->id : $post->activityId;
	}
}
