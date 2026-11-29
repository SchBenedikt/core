<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterMatch;
use AlohaSocial\Core\Domain\Timeline\ConversationGroup;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\ConversationGroupingService;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\Time;

/**
 * `GET /api/v1/timelines/home?limit=&before=&before_id=&include_filtered=&grouped=`
 *
 * With `grouped=1` the page keeps its chronological anchors but visible
 * replies that resolve to a verified root collapse into a `conversation`
 * payload on the anchor row: canonical parent context (or a neutral
 * placeholder when the parent is missing or restricted), participants and a
 * bounded reply list. Grouping always fetches replies, so it overrides the
 * hide-replies preference; without the flag the response is unchanged.
 * Filters run after the timeline has applied visibility and block rules. A
 * hidden entry is removed from the page; a warned entry stays, carries its
 * `filtered` evidence and has its content redacted until the reader asks for
 * it with `include_filtered`. The handler over-fetches one extra batch so a
 * page filtered down does not come back half empty.
 */
final class HomeTimelineHandler implements Handler
{
	private const MAX_FILTER_SCAN = 200;

	public function __construct(
		private readonly TimelineService $timelines,
		private readonly ?MediaService $media = null,
		private readonly ?FilterService $filters = null,
		private readonly ?FeedPreferenceService $feedPreferences = null,
		private readonly ?FeedMarkerService $feedMarkers = null,
		private readonly ?ConversationGroupingService $grouping = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$fetch = min(TimelineService::MAX_LIMIT, $limit * 2);
		$before = $request->queryParam('before');
		$beforeId = $request->queryParam('before_id');
		// Query parameters win over the reader's persisted preference, which
		// in turn falls back to the historical defaults: replies hidden,
		// boosts shown. A viewer who wants conversation content opts in with
		// hide_replies=false or the feed preferences route.
		$stored = $this->feedPreferences?->preference($userId);
		$hideBoostsParam = $request->queryParam('hide_boosts');
		$hideBoosts = $hideBoostsParam === null
			? ($stored->hideBoosts ?? false)
			: in_array(strtolower($hideBoostsParam), ['1', 'true'], true);
		$hideRepliesParam = $request->queryParam('hide_replies');
		$hideReplies = $hideRepliesParam === null
			? ($stored->hideReplies ?? true)
			: !in_array(strtolower($hideRepliesParam), ['0', 'false', 'no'], true);
		$groupedParam = $request->queryParam('grouped');
		$grouped = $this->grouping !== null
			&& $groupedParam !== null
			&& in_array(strtolower($groupedParam), ['1', 'true', 'yes'], true);
		if ($grouped) {
			// Grouping is the reply presentation: replies must be fetched so
			// they can collapse into their conversation instead of vanishing.
			$hideReplies = false;
		}
		$kept = [];
		$matches = [];
		$scanned = 0;
		$nextBefore = null;
		$nextBeforeId = null;
		$hasMore = false;

		try {
			// A hidden run must not make a populated feed look empty. Bound one
			// request's work; the returned cursor lets the client continue through
			// long runs of hidden entries without repeating already scanned rows.
			while ($scanned < self::MAX_FILTER_SCAN && count($kept) <= $limit) {
				$posts = $this->timelines->home(
					$userId,
					$fetch,
					$before,
					$beforeId,
					hideReplies: $hideReplies,
					hideBoosts: $hideBoosts,
				);
				if ($posts === []) {
					break;
				}

				$exhausted = count($posts) < $fetch;
				$continued = false;

				foreach ($posts as $entry) {
					++$scanned;
					$nextBefore = Time::format($entry->publishedAt);
					$nextBeforeId = $entry->id;
					$match = $this->filters?->matchEntry($userId, FilterContext::Home, $entry);
					if ($match?->action === FilterAction::Hide) {
						if ($scanned >= self::MAX_FILTER_SCAN) {
							$continued = true;
							break;
						}

						continue;
					}

					if ($match !== null) {
						$matches[$entry->id] = $match;
					}

					$kept[] = $entry;
					if (count($kept) > $limit) {
						$continued = true;
						break;
					}
					if ($scanned >= self::MAX_FILTER_SCAN) {
						$continued = true;
						break;
					}
				}

				if (count($kept) > $limit) {
					$hasMore = true;
					$next = $kept[$limit - 1];
					$nextBefore = Time::format($next->publishedAt);
					$nextBeforeId = $next->id;
					break;
				}

				if ($continued) {
					$hasMore = true;
					break;
				}

				if ($exhausted || $nextBefore === null || $nextBeforeId === null) {
					break;
				}
				$before = $nextBefore;
				$beforeId = $nextBeforeId;
			}
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		$includeFiltered = FilterRequestParser::includeFiltered($request);
		$page = array_slice($kept, 0, $limit);

		if ($grouped) {
			$posts = $this->groupedPosts($page, $userId, $matches, $includeFiltered);
		} else {
			$posts = [];
			foreach ($this->presentEntries($page) as $row) {
				$posts[] = $this->applyEntryFilters($row, $matches, $includeFiltered);
			}
		}

		return Response::json([
			'posts' => $posts,
			'has_more' => $hasMore,
			'next_before' => $hasMore ? $nextBefore : null,
			'next_before_id' => $hasMore ? $nextBeforeId : null,
			'read_boundary' => FeedMarkerBoundary::present($this->feedMarkers, $userId, 'home'),
		]);
	}

	/**
	 * Present one page with conversations collapsed onto their anchors.
	 *
	 * Member replies are presented through the same media path as top-level
	 * rows and carry their own filter evidence; the cursor fields stay on the
	 * raw scanned entries, so grouping never changes pagination.
	 *
	 * @param list<TimelineEntry>                          $page
	 * @param array<string, FilterMatch>                   $matches
	 *
	 * @return list<array<string, mixed>>
	 */
	private function groupedPosts(array $page, string $userId, array $matches, bool $includeFiltered): array
	{
		$grouping = $this->grouping;
		if ($grouping === null) {
			return [];
		}

		$items = $grouping->group($page, $userId);
		$entries = [];
		foreach ($items as $item) {
			$entries[] = $item['entry'];
			$conversation = $item['conversation'];
			if ($conversation instanceof ConversationGroup) {
				foreach ($conversation->members as $member) {
					$entries[] = $member;
				}
			}
		}

		$rows = $this->presentEntries($entries);
		$posts = [];
		foreach ($items as $item) {
			$row = $rows[$item['entry']->id] ?? $item['entry']->toArray();
			$row = $this->applyEntryFilters($row, $matches, $includeFiltered);

			$conversation = $item['conversation'];
			if ($conversation instanceof ConversationGroup) {
				$replies = [];
				foreach ($conversation->members as $member) {
					$memberRow = $rows[$member->id] ?? $member->toArray();
					$replies[] = $this->applyEntryFilters($memberRow, $matches, $includeFiltered);
				}
				$row['conversation'] = $conversation->toArray($replies);
			}

			$posts[] = $row;
		}

		return $posts;
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return array<string, array<string, mixed>> presented rows keyed by entry id
	 */
	private function presentEntries(array $entries): array
	{
		$presented = $this->media === null
			? array_map(static fn (TimelineEntry $entry): array => $entry->toArray(), $entries)
			: $this->media->presentTimelineEntries($entries);

		$rows = [];
		foreach ($presented as $row) {
			$rows[$row['id']] = $row;
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param array<string, FilterMatch> $matches
	 *
	 * @return array<string, mixed>
	 */
	private function applyEntryFilters(array $row, array $matches, bool $includeFiltered): array
	{
		$match = $matches[$row['id']] ?? null;
		if (!$match instanceof FilterMatch || $this->filters === null) {
			return $row;
		}

		$row['filtered'] = [$this->filters->filterBlock($match)];
		if (!$includeFiltered) {
			$row = $this->filters->redact($row);
		}

		return $row;
	}
}
