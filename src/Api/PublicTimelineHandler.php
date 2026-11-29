<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;

/**
 * `GET /api/v1/timelines/public?limit=&before=&before_id=&include_filtered=&media=`
 *
 * Anonymous readers have no rules, so the page is unfiltered. A signed-in
 * reader gets the same visibility decision as before, followed by the
 * reader-private `public` context rules.
 */
final class PublicTimelineHandler implements Handler
{
	private readonly ?PostFilterPresenter $presenter;

	public function __construct(
		private readonly TimelineService $timelines,
		private readonly ?MediaService $media = null,
		?FilterService $filters = null,
		private readonly ?FeedPreferenceService $feedPreferences = null,
		private readonly ?FeedMarkerService $feedMarkers = null,
		private readonly ?TimelinePageBudget $pageBudget = null,
	) {
		$this->presenter = $filters === null ? null : new PostFilterPresenter($filters, $media);
	}

	public function handle(Request $request): Response
	{
		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$batchSize = min(TimelineService::MAX_LIMIT, $limit * 2);

		$media = $request->queryParam('media');
		$mediaKind = $media === null ? null : MediaKind::tryFrom($media);
		if ($media !== null && $mediaKind === null) {
			throw HttpException::validationFailed(['media' => 'Use image, video or audio.']);
		}

		$anonymous = $this->presenter === null || $request->userId === null;
		$presenter = $this->presenter;
		$userId = $request->userId;
		$includeFiltered = FilterRequestParser::includeFiltered($request);
		// Signed-in readers get the same reply control as the home timeline:
		// an explicit query parameter wins, then the stored preference, then
		// the historical hide. Anonymous reads are unchanged.
		$hideRepliesParam = $request->queryParam('hide_replies');
		$hideReplies = $hideRepliesParam !== null
			? !in_array(strtolower($hideRepliesParam), ['0', 'false', 'no'], true)
			: $userId !== null && ($this->feedPreferences?->preference($userId)->hideReplies ?? true);

		try {
			$page = PostTimelinePage::collect(
				$limit,
				$batchSize,
				fn (?string $before, ?string $beforeId, int $count): array => $this->timelines->public(
					$count,
					$before,
					$beforeId,
					hideReplies: $hideReplies,
					mediaKind: $mediaKind,
					viewerId: $userId,
				),
				$anonymous
					? fn (array $posts): array => $this->media === null
						? array_map(static fn ($post): array => $post->toArray(), $posts)
						: $this->media->presentPosts($posts)
					: fn (array $posts): array => $presenter->present(
						(string) $userId,
						FilterContext::Public,
						$posts,
						$includeFiltered,
					),
				$request->queryParam('before'),
				$request->queryParam('before_id'),
				$this->pageBudget?->pageScanLimit ?? PostTimelinePage::SCAN_LIMIT,
			);
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		return PostTimelinePage::response($page['source'], $page['presented'], $limit, $page['more'], [
			'read_boundary' => FeedMarkerBoundary::present($this->feedMarkers, $userId, 'public'),
		]);
	}
}
