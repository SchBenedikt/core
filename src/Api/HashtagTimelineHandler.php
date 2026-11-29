<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\TimelineScope;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\InvalidHashtagException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ReplyAudienceService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;

/**
 * `GET /api/v1/timelines/tag/{tag}?limit=&before=&before_id=&include_filtered=&scope=`
 *
 * A public tag timeline. Followers-only and direct posts are never included,
 * so the route needs no viewer and cannot leak a restricted post through a
 * guessed tag. A signed-in reader's `public` rules apply before projection.
 */
final class HashtagTimelineHandler implements Handler
{
	private readonly ?PostFilterPresenter $presenter;

	public function __construct(
		private readonly TimelineService $timelines,
		private readonly ?MediaService $media = null,
		?FilterService $filters = null,
		private readonly ?FeedPreferenceService $feedPreferences = null,
		private readonly ?FeedMarkerService $feedMarkers = null,
		private readonly ?TimelinePageBudget $pageBudget = null,
		private readonly ?AiContentService $aiContent = null,
		private readonly ?ReplyAudienceService $replyAudience = null,
	) {
		$this->presenter = $filters === null ? null : new PostFilterPresenter($filters, $media, $aiContent);
	}

	public function handle(Request $request): Response
	{
		$rawTag = (string) $request->attribute('tag', '');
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

		$scope = TimelineScope::Local;
		$scopeParam = $request->queryParam('scope');
		if ($scopeParam !== null) {
			$scope = TimelineScope::parse($scopeParam);
			if ($scope === null) {
				throw HttpException::validationFailed(['scope' => 'Use local, federated or all.']);
			}
		}

		$cursorTag = FeedCursorVersion::tag([
			'tag',
			$rawTag,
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
				fn (?string $before, ?string $beforeId, int $count): array => $this->timelines->tag(
					$rawTag,
					$count,
					$before,
					$beforeId,
					hideReplies: $hideReplies,
					viewerId: $userId,
					scope: $scope,
				),
				$anonymous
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
		} catch (InvalidHashtagException $exception) {
			throw HttpException::badRequest('invalid_tag', $exception->getMessage());
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		$tag = Hashtags::normalize($rawTag) ?? '';

		return PostTimelinePage::response($page['source'], $page['presented'], $limit, $page['more'], [
			'tag' => $tag,
			'read_boundary' => FeedMarkerBoundary::present($this->feedMarkers, $userId, 'tag:' . $tag),
		], $cursorTag);
	}
}
