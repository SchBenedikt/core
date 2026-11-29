<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\TimelineScope;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\FollowedHashtagService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ReplyAudienceService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;

/**
 * `GET /api/v1/timelines/followed_tags?limit=&before=&before_id=&include_filtered=&scope=`
 *
 * Posts carrying any tag the caller follows. The same limit, exclusive
 * timestamp cursor and public/unlisted visibility rules as the public tag
 * timeline apply, and the caller's `public` filter rules run before
 * projection.
 */
final class FollowedHashtagTimelineHandler implements Handler
{
	private readonly ?PostFilterPresenter $presenter;

	public function __construct(
		private readonly FollowedHashtagService $followedTags,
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
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$tags = $this->followedTags->tags($userId);
		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$batchSize = min(TimelineService::MAX_LIMIT, $limit * 2);

		$presenter = $this->presenter;
		$includeFiltered = FilterRequestParser::includeFiltered($request);
		$stored = $this->feedPreferences?->preference($userId);
		$replyMode = FeedReplyMode::resolve($request, $stored, true);
		$hideReplies = $replyMode === FeedPreference::REPLY_MODE_NONE;
		$followedReplies = FeedReplyMode::followedSet($replyMode, $userId, $this->replyAudience);
		$sources = FeedDisplayFilters::sources($request, $stored);
		$languages = FeedDisplayFilters::languages($request, $stored);

		$scope = TimelineScope::Local;
		$scopeParam = $request->queryParam('scope');
		if ($scopeParam !== null) {
			$scope = TimelineScope::parse($scopeParam);
			if ($scope === null) {
				throw HttpException::validationFailed(['scope' => 'Use local, federated or all.']);
			}
		}

		$cursorTag = FeedCursorVersion::tag([
			'followed_tags',
			implode(',', $tags),
			$replyMode,
			$scope->value,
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
				fn (?string $before, ?string $beforeId, int $count): array => $this->timelines->followedTags(
					$tags,
					$count,
					$before,
					$beforeId,
					hideReplies: $hideReplies,
					viewerId: $userId,
					scope: $scope,
				),
				$presenter === null
					? fn (array $posts): array => PostTimelinePage::presentRows(
						$this->media,
						FeedDisplayFilter::rows(
							ReplyAudienceService::visiblePosts($posts, $followedReplies),
							$sources,
							$languages,
						),
						$this->aiContent,
					)
					: fn (array $posts): array => $presenter->present(
						$userId,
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
			'tags' => $tags,
		], $cursorTag);
	}
}
