<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Support\Time;

/** Builds cursor metadata after applying reader-specific presentation filters. */
final class PostTimelinePage
{
	/**
	 * Total source posts one request may scan while filling a page. Reader
	 * filters can hide most of a batch, so a single fetch is not enough — but
	 * the scan stays bounded so a hostile filter set cannot turn one page
	 * request into an unbounded read.
	 */
	public const SCAN_LIMIT = 200;

	/**
	 * Fetches batches until the presented page reaches the limit, the source
	 * is exhausted, or {@see SCAN_LIMIT} posts were inspected.
	 *
	 * @param callable(?string, ?string, int): list<Post>              $fetch
	 * @param callable(list<Post>): list<array<string, mixed>>         $present
	 *
	 * @return array{source: list<Post>, presented: list<array<string, mixed>>, more: bool}
	 */
	public static function collect(
		int $limit,
		int $batchSize,
		callable $fetch,
		callable $present,
		?string $before,
		?string $beforeId,
	): array {
		$source = [];
		$presented = [];
		$cursorBefore = $before;
		$cursorId = $beforeId;
		$more = false;

		while (count($presented) < $limit && count($source) < self::SCAN_LIMIT) {
			$batch = $fetch($cursorBefore, $cursorId, $batchSize);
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
			$cursorId = $last->id;
			$more = count($batch) === $batchSize;
			if (!$more) {
				break;
			}
		}

		return ['source' => $source, 'presented' => $presented, 'more' => $more];
	}

	/**
	 * @param list<Post>                 $sourcePosts
	 * @param list<array<string, mixed>> $presentedPosts
	 * @param array<string, mixed>       $metadata
	 */
	public static function response(array $sourcePosts, array $presentedPosts, int $limit, bool $moreAvailable, array $metadata = []): Response
	{
		$posts = array_slice($presentedPosts, 0, $limit);
		$hasMore = count($presentedPosts) > $limit || $moreAvailable;
		$cursorPost = null;

		if ($hasMore && count($presentedPosts) > $limit) {
			$lastVisibleId = $posts[array_key_last($posts)]['id'] ?? null;
			foreach ($sourcePosts as $sourcePost) {
				if ($sourcePost->id === $lastVisibleId) {
					$cursorPost = $sourcePost;
					break;
				}
			}
		}

		if ($hasMore && $cursorPost === null && $sourcePosts !== []) {
			$cursorPost = $sourcePosts[array_key_last($sourcePosts)];
		}

		return Response::json($metadata + [
			'posts' => $posts,
			'has_more' => $hasMore,
			'next_before' => $cursorPost instanceof Post ? Time::format($cursorPost->publishedAt) : null,
			'next_before_id' => $cursorPost?->id,
		]);
	}
}
