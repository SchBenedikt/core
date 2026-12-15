<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterMatch;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\MediaService;

use function array_map;
use function strip_tags;

/**
 * Applies the reader's rules and then presents a page of posts.
 *
 * The list handlers share this so a `hide` cannot be forgotten in one
 * surface or a `warn` redacted differently in another. Media is optional, the
 * same way the routes work without a blob store.
 *
 * A page may mix local `Post` rows with federated `RemotePost` rows: local
 * posts keep the full media and link-card projection and are filtered on
 * content, warning, poll options and alt texts; remote rows are filtered on
 * their stored text and warning and presented as the stored document plus
 * their timeline key. Both kinds carry a `source` marker so a client can
 * tell where a row came from.
 */
final class PostFilterPresenter
{
	public function __construct(
		private readonly FilterService $filters,
		private readonly ?MediaService $media,
		private readonly ?AiContentService $aiContent = null,
	) {
	}

	/**
	 * @param list<Post|RemotePost> $posts
	 *
	 * @return list<array<string, mixed>>
	 */
	public function present(
		string $userId,
		FilterContext $context,
		array $posts,
		bool $includeFiltered,
	): array {
		$localPosts = [];
		$remotePosts = [];
		foreach ($posts as $post) {
			if ($post instanceof Post) {
				$localPosts[] = $post;
			} else {
				$remotePosts[] = $post;
			}
		}

		$altTexts = $this->media?->altTextsForPosts($localPosts) ?? [];
		// One rules/preference load for the whole page instead of per post.
		$localMatches = $this->filters->matchPosts($userId, $context, $localPosts, $altTexts);
		$remoteRules = null;

		// One slot per input row, in input order: the kept local and remote
		// queues are presented in batch afterwards and re-interleaved here.
		$slots = [];
		$keptLocal = [];
		$keptRemote = [];
		foreach ($posts as $post) {
			if ($post instanceof Post) {
				$match = $localMatches[$post->id] ?? null;
				if ($match?->action === FilterAction::Hide) {
					continue;
				}

				$keptLocal[] = $post;
				$slots[] = ['local' => count($keptLocal) - 1, 'remote' => null, 'match' => $match];
				continue;
			}

			$remoteRules ??= $this->filters->activeFor($userId, $context);
			$match = $remoteRules === []
				? null
				: $this->filters->matchTexts(
					$remoteRules,
					$context,
					[strip_tags($post->content), $post->contentWarning ?? ''],
				);
			if ($match?->action === FilterAction::Hide) {
				continue;
			}

			$keptRemote[] = $post;
			$slots[] = ['local' => null, 'remote' => count($keptRemote) - 1, 'match' => $match];
		}

		$localRows = $this->media === null
			? array_map(
				static fn (Post $post): array => $post->toArray() + ['source' => 'local'],
				$keptLocal,
			)
			: array_map(
				static fn (array $row): array => $row + ['source' => 'local'],
				$this->media->presentPosts($keptLocal, $userId),
			);
		$remoteRows = array_map(
			static fn (RemotePost $post): array => $post->toArray() + [
				'id' => $post->activityId,
				'source' => 'remote',
			],
			$keptRemote,
		);

		$presented = [];
		$matches = [];
		foreach ($slots as $slot) {
			$row = $slot['local'] !== null ? $localRows[$slot['local']] : $remoteRows[$slot['remote']];
			if ($slot['match'] instanceof FilterMatch) {
				$matches[$row['id']] = $slot['match'];
			}

			$presented[] = $row;
		}

		if ($this->aiContent !== null) {
			$labels = [];
			foreach ($keptLocal as $post) {
				$labels[$post->id] = $this->aiContent->isAiGenerated($post->content);
			}
			foreach ($keptRemote as $post) {
				$labels[$post->activityId] = $this->aiContent->isAiGenerated($post->content);
			}

			foreach ($presented as $index => $row) {
				if (is_array($row) && isset($labels[$row['id']])) {
					$presented[$index]['ai_generated'] = $labels[$row['id']];
				}
			}
		}

		if ($matches === []) {
			return $presented;
		}

		foreach ($presented as $index => $row) {
			$match = $matches[$row['id']] ?? null;
			if (!$match instanceof FilterMatch) {
				continue;
			}

			$presented[$index]['filtered'] = [$this->filters->filterBlock($match)];
			if (!$includeFiltered) {
				$presented[$index] = $this->filters->redact($presented[$index]);
			}
		}

		return $presented;
	}
}
