<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Post\Links;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ReplyAudienceService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;

/**
 * `GET /api/v1/timelines/link?url=&limit=&before=&before_id=&include_filtered=`
 *
 * A public link timeline: posts carrying exactly one normalized URL. The
 * reference `/timelines/link` answers an empty page for a missing or unknown
 * URL; normalization here gives the same result — a URL no post could have
 * indexed matches nothing. Followers-only and direct posts are never
 * included, so the route needs no viewer and cannot leak a restricted post
 * through a guessed link.
 */
final class LinkTimelineHandler implements Handler
{
	private readonly ?PostFilterPresenter $presenter;

	public function __construct(
		private readonly TimelineService $timelines,
		private readonly ?MediaService $media = null,
		?FilterService $filters = null,
		private readonly ?FeedPreferenceService $feedPreferences = null,
		private readonly ?TimelinePageBudget $pageBudget = null,
		private readonly ?AiContentService $aiContent = null,
		private readonly ?ReplyAudienceService $replyAudience = null,
	) {
		$this->presenter = $filters === null ? null : new PostFilterPresenter($filters, $media, $aiContent);
	}

	public function handle(Request $request): Response
	{
		$rawUrl = (string) $request->queryParam('url', '');
		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$batchSize = min(TimelineService::MAX_LIMIT, $limit * 2);

		$anonymous = $this->presenter === null || $request->userId === null;
		$presenter = $this->presenter;
		$userId = $request->userId;
		$includeFiltered = FilterRequestParser::includeFiltered($request);
		$stored = $userId === null ? null : $this->feedPreferences?->preference($userId);
		$replyMode = FeedReplyMode::resolve($request, $stored, $userId !== null);
		$hideReplies = $replyMode === FeedPreference::REPLY_MODE_NONE;
		$followedReplies = FeedReplyMode::followedSet($replyMode, $userId, $this->replyAudience);
		$sources = FeedDisplayFilters::sources($request, $stored);
		$languages = FeedDisplayFilters::languages($request, $stored);

		$cursorTag = FeedCursorVersion::tag([
			'link',
			$rawUrl,
			$replyMode,
			implode(',', $sources),
			implode(',', $languages),
		]);
		[$before, $beforeId] = FeedCursorVersion::apply(
			$request->queryParam('before'),
			$request->queryParam('before_id'),
			$cursorTag,
		);

		try {
			$page = PostTimelinePage::collect(
				$limit,
				$batchSize,
				fn (?string $before, ?string $beforeId, int $count): array => $this->timelines->links(
					$rawUrl,
					$count,
					$before,
					$beforeId,
					hideReplies: $hideReplies,
					viewerId: $userId,
				),
				$anonymous
					? fn (array $posts): array => $this->media === null
					? array_map(
						fn (Post $post): array => $this->decorate($post->toArray(), $post->content),
						FeedDisplayFilter::rows(
							ReplyAudienceService::visiblePosts($posts, $followedReplies),
							$sources,
							$languages,
						),
					)
					: $this->media->presentPosts(FeedDisplayFilter::rows(
						ReplyAudienceService::visiblePosts($posts, $followedReplies),
						$sources,
						$languages,
					), $userId)
					: fn (array $posts): array => $presenter->present(
						(string) $userId,
						FilterContext::Public,
						FeedDisplayFilter::rows(
							ReplyAudienceService::visiblePosts($posts, $followedReplies),
							$sources,
							$languages,
						),
						$includeFiltered,
					),
				$before,
				$beforeId,
				$this->pageBudget?->pageScanLimit ?? PostTimelinePage::SCAN_LIMIT,
			);
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		return PostTimelinePage::response($page['source'], $page['presented'], $limit, $page['more'], [
			'url' => Links::normalize($rawUrl) ?? '',
		], $cursorTag);
	}
	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array<string, mixed>
	 */
	private function decorate(array $row, string $content): array
	{
		$row['ai_generated'] = $this->aiContent?->isAiGenerated($content) ?? false;

		return $row;
	}

}
